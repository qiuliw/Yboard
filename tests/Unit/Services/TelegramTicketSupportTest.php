<?php

namespace Tests\Unit\Services;

use App\Jobs\SendTelegramJob;
use App\Models\Plugin;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TelegramTicketSupportTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_tickets_are_notified_and_can_be_replied_to_through_telegram(): void
    {
        Queue::fake();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        Plugin::create(['code' => 'telegram', 'name' => 'Telegram Bot 集成', 'version' => '1.0.1', 'is_enabled' => true]);
        $plugin = (new PluginManager())->getEnabledPlugins()['telegram'];

        $customer = $this->createUser();
        $staff = $this->createUser(['is_staff' => true, 'telegram_id' => 123456789]);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/user/ticket/save', [
            'subject' => 'Client ticket', 'level' => 1, 'message' => 'Please check my plan',
        ])->assertOk()->assertJsonPath('data', true);
        $ticket = Ticket::where('user_id', $customer->id)->sole();
        Queue::assertPushed(SendTelegramJob::class, 1);

        $this->assertTrue($plugin->handleMessage(false, [(object) [
            'message_type' => 'reply_message',
            'is_private' => true,
            'chat_id' => $staff->telegram_id,
            'reply_text' => "📮 工单提醒 #{$ticket->id}",
            'text' => 'Your plan is active',
        ]]));

        $this->getJson("/api/v1/user/ticket/fetch?id={$ticket->id}")
            ->assertOk()
            ->assertJsonPath('data.reply_status', Ticket::REPLY_STATUS_REPLIED)
            ->assertJsonPath('data.message.0.is_me', true)
            ->assertJsonPath('data.message.1.is_me', false)
            ->assertJsonPath('data.message.1.message', 'Your plan is active');

        Sanctum::actingAs($this->createUser());
        $this->getJson("/api/v1/user/ticket/fetch?id={$ticket->id}")->assertStatus(400);
    }

    private function createUser(array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => Str::random(12) . '@example.com',
            'password' => 'fixture',
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
        ]);
    }
}
