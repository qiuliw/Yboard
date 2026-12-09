<?php

namespace Tests\Unit\Services;

use App\Jobs\SendTelegramJob;
use App\Models\Plugin;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Plugin\PluginManager;
use App\Services\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Plugin\CustomerSupport\Jobs\SendSupportNotification;
use Plugin\CustomerSupport\SupportAttachments;
use Plugin\CustomerSupport\SupportChat;
use Plugin\CustomerSupport\SupportMessage;
use Plugin\CustomerSupport\SupportTelegram;
use Tests\TestCase;

class CustomerSupportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $manager = app(PluginManager::class);
        $manager->install('customer_support');
        Plugin::where('code', 'customer_support')->update(['is_enabled' => true]);
        $this->app->forgetInstance(PluginManager::class);
    }

    public function test_lemon_and_web_tickets_use_the_same_bot_but_separate_message_history(): void
    {
        Queue::fake();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        admin_setting(['telegram_bot_token' => 'fixture-bot-token']);
        Plugin::create(['code' => 'telegram', 'name' => 'Telegram Bot 集成', 'version' => '1.0.1', 'is_enabled' => true]);
        $user = $this->user();
        $staff = $this->user(['is_staff' => true, 'telegram_id' => 123456789]);
        $otherStaff = $this->user(['is_staff' => true, 'telegram_id' => 123456790]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/user/ticket/save', [
            'subject' => 'Web ticket', 'level' => 1, 'message' => 'First message on the website',
        ])->assertOk();
        $ticket = Ticket::where('user_id', $user->id)->sole();

        $text = 'Lemon message referring to 工单ID: ' . $ticket->id;
        $messageId = $this->postJson(SupportChat::BASE_PATH . '/messages/', ['content' => $text])
            ->assertCreated()->assertJsonPath('sender_type', 'user')->assertJsonPath('read', true)->json('id');
        $this->assertSame(1, Ticket::where('user_id', $user->id)->count());
        $this->assertSame(1, $ticket->messages()->count());
        Queue::assertPushed(SendTelegramJob::class, 2);
        Queue::assertPushed(SendSupportNotification::class, 2);

        $notice = Queue::pushed(SendSupportNotification::class, fn ($job) => $job->chatId === $staff->telegram_id)->sole();
        $notice->handle(app(SupportTelegram::class), app(TelegramService::class));
        $sent = Http::recorded(fn ($request) => str_contains($request->url(), '/sendMessage'))->last()[0];
        parse_str(parse_url($sent->url(), PHP_URL_QUERY), $query);
        $reference = $query['text'];
        $this->assertStringStartsWith("Lemon 在线客服 #{$messageId}.", $reference);
        $this->assertStringContainsString($text, $reference);

        Redis::shouldReceive('publish')->once()->withArgs(function (string $channel, string $data) use ($user) {
            $payload = json_decode($data, true);
            return $channel === SupportChat::REPLY_CHANNEL && $payload['user_id'] === $user->id
                && $payload['message']['sender_type'] === 'agent' && $payload['message']['content'] === 'Reply from Telegram';
        });
        $this->telegramReply($otherStaff->telegram_id, 10, $reference, 'Wrong staff chat');
        $this->telegramReply($staff->telegram_id, 10, $reference, 'Reply from Telegram');
        $this->telegramReply($staff->telegram_id, 10, $reference, 'Reply from Telegram');
        $this->assertSame(1, $ticket->messages()->count());

        $reply = SupportMessage::whereNotNull('agent_id')->sole();
        $this->getJson(SupportChat::BASE_PATH . '/messages/?limit=1&offset=1')->assertOk()
            ->assertJsonPath('total', 2)->assertJsonCount(1, 'items')->assertJsonPath('items.0.content', $text);
        $this->telegramReply($staff->telegram_id, 11, "📮 工单提醒 #{$ticket->id}", 'Separate reply to the web ticket');
        $this->getJson('/api/v1/user/ticket/fetch?id=' . $ticket->id)->assertOk()
            ->assertJsonPath('data.message.1.message', 'Separate reply to the web ticket');
        $this->get(SupportChat::BASE_PATH . '/messages/unread')->assertOk()->assertContent('1');

        Sanctum::actingAs($this->user());
        $this->getJson(SupportChat::BASE_PATH . '/messages/')->assertOk()->assertJsonPath('total', 0);
        $this->postJson(SupportChat::BASE_PATH . '/messages/mark-read', ['message_ids' => [$reply->id]])
            ->assertOk()->assertJsonPath('message_ids', []);

        Sanctum::actingAs($user);
        $this->postJson(SupportChat::BASE_PATH . '/messages/mark-read', ['message_ids' => [(string) $reply->id]])
            ->assertOk()->assertJsonPath('message_ids', [$reply->id]);
        $this->get(SupportChat::BASE_PATH . '/messages/unread')->assertOk()->assertContent('0');
        $this->getJson(SupportChat::BASE_PATH . '/messages/')->assertOk()
            ->assertJsonPath('items.0.id', $reply->id)->assertJsonPath('items.0.read', true);
    }

    public function test_a_lemon_attachment_requires_its_owner_or_a_valid_share_link(): void
    {
        Storage::fake('local');
        $owner = $this->user();
        Sanctum::actingAs($owner);
        $photo = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0ioAAAAASUVORK5CYII=');
        $attachment = $this->post(SupportChat::BASE_PATH . '/files/upload', [
            'file' => UploadedFile::fake()->createWithContent('photo.png', $photo),
        ])->assertCreated()->assertJsonPath('mime_type', 'image/png')->json();

        Sanctum::actingAs($this->user());
        $this->get(SupportChat::BASE_PATH . $attachment['file_url'])->assertNotFound();
        $this->postJson(SupportChat::BASE_PATH . '/files/send-with-attachment', [
            'attachment_ids' => [$attachment['id']],
        ])->assertUnprocessable();

        Sanctum::actingAs($owner);
        $messageId = $this->postJson(SupportChat::BASE_PATH . '/files/send-with-attachment', [
            'content' => 'Screenshot', 'attachment_ids' => [$attachment['id']],
        ])->assertCreated()->assertJsonPath('content', 'Screenshot')
            ->assertJsonPath('attachments.0.file_url', $attachment['file_url'])->json('id');
        $this->get(SupportChat::BASE_PATH . $attachment['file_url'])->assertOk()->assertStreamedContent($photo);
        $this->get(SupportChat::BASE_PATH . '/files/shared/' . $attachment['id'])->assertForbidden();

        $link = app(SupportAttachments::class)->telegramLinks($messageId)[0];
        preg_match('~https?://[^\s]+~', $link, $matches);
        $uri = parse_url($matches[0]);
        Sanctum::actingAs($this->user());
        $this->get($uri['path'] . '?' . $uri['query'])->assertOk()->assertStreamedContent($photo);
        $this->travel(25)->hours();
        $this->get($uri['path'] . '?' . $uri['query'])->assertForbidden();
    }

    public function test_lemon_chat_has_no_ticket_lifecycle_or_reply_wait(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        admin_setting(['ticket_must_wait_reply' => 1]);
        $this->postJson(SupportChat::BASE_PATH . '/messages/', ['content' => 'First question'])->assertCreated();
        $this->postJson(SupportChat::BASE_PATH . '/messages/', ['content' => 'Another question'])->assertCreated();
        $this->assertDatabaseMissing('v2_ticket', ['user_id' => $user->id]);
        $this->getJson(SupportChat::BASE_PATH . '/messages/')->assertOk()->assertJsonPath('total', 2);
    }

    private function telegramReply(int $chatId, int $messageId, string $reference, string $text): void
    {
        $this->postJson('/api/v1/guest/telegram/webhook?access_token=' . md5('fixture-bot-token'), [
            'message' => [
                'message_id' => $messageId,
                'chat' => ['id' => $chatId, 'type' => 'private'],
                'text' => $text,
                'reply_to_message' => ['text' => $reference],
            ],
        ])->assertSuccessful();
    }

    private function user(array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => Str::random(12) . '@example.com',
            'password' => 'fixture',
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
        ]);
    }
}
