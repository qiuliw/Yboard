<?php

namespace Plugin\CustomerSupport\Jobs;

use App\Services\TelegramService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Plugin\CustomerSupport\SupportTelegram;

class SendSupportNotification implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;
    public int $timeout = 30;

    public function __construct(public int $messageId, public int $chatId)
    {
        $this->onQueue('send_telegram');
    }

    public function handle(SupportTelegram $support, TelegramService $bot): void
    {
        $support->deliver($this->messageId, $this->chatId, $bot);
    }
}
