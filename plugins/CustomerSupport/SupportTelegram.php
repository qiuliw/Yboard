<?php

namespace Plugin\CustomerSupport;

use App\Models\Plugin;
use App\Models\User;
use App\Services\TelegramService;
use Illuminate\Database\Eloquent\Builder;
use Plugin\CustomerSupport\Jobs\SendSupportNotification;
use RuntimeException;

class SupportTelegram
{
    private const HEADER = 'Lemon 在线客服 #';

    public function __construct(private SupportAttachments $attachments)
    {
    }

    public function notify(SupportMessage $message): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $this->staff()->distinct()->pluck('telegram_id')->each(
            fn ($chatId) => SendSupportNotification::dispatch($message->id, (int) $chatId)
        );
    }

    public function deliver(int $messageId, int $chatId, TelegramService $bot): void
    {
        if (!$this->isEnabled() || !$this->staff()->where('telegram_id', $chatId)->exists()) {
            return;
        }

        $message = SupportMessage::whereNull('agent_id')->find($messageId);
        $customer = $message ? User::find($message->user_id) : null;
        if (!$customer) {
            return;
        }

        $reference = self::HEADER . $message->id . '.' . $this->signature($chatId, $message->id);
        $lines = [$reference, '账号：' . $customer->email, $message->content, ...$this->attachments->telegramLinks($message->id)];
        $bot->sendMessage($chatId, implode("\n", $lines));
    }

    public function handleReply(bool $handled, array $data): bool
    {
        $message = $data[0];
        if ($handled || $message->message_type !== 'reply_message'
            || !str_starts_with($message->reply_text, self::HEADER)) {
            return $handled;
        }

        if (!$message->is_private || !$this->isEnabled()
            || !preg_match('/^Lemon 在线客服 #(\d{1,18})\.([a-f0-9]{64})(?:\r?\n|$)/D', $message->reply_text, $reference)) {
            return true;
        }

        $chatId = (int) $message->chat_id;
        $messageId = (int) $reference[1];
        if (!hash_equals($this->signature($chatId, $messageId), $reference[2])) {
            return true;
        }

        $agent = $this->staff()->where('telegram_id', $chatId)->first();
        $source = SupportMessage::whereNull('agent_id')->find($messageId);
        $content = trim($message->text);
        if ($agent && $source && (int) $message->message_id > 0 && $content !== '') {
            app(SupportChat::class)->receiveReply($source, $agent, $chatId, (int) $message->message_id, $content);
        }

        return true;
    }

    private function staff(): Builder
    {
        return User::whereNotNull('telegram_id')->where('banned', false)
            ->where(fn (Builder $users) => $users->where('is_admin', true)->orWhere('is_staff', true));
    }

    private function signature(int $chatId, int $messageId): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('Lemon support requires an application key.');
        }

        return hash_hmac('sha256', "lemon-support:{$chatId}:{$messageId}", $key);
    }

    private function isEnabled(): bool
    {
        return admin_setting('telegram_bot_token')
            && Plugin::whereIn('code', ['customer_support', 'telegram'])->where('is_enabled', true)->count() === 2;
    }
}
