<?php

namespace Plugin\LemonSupport;

use App\Services\Plugin\AbstractPlugin;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        $this->filter('websocket.protocols', [self::class, 'registerProtocol']);
        $this->listen('ticket.reply.admin.after', [self::class, 'publishReply']);
    }

    public static function registerProtocol(array $protocols): array
    {
        $protocols[SupportChat::BASE_PATH . '/ws'] = app(SupportWebSocket::class);

        return $protocols;
    }

    public static function publishReply(array $payload): void
    {
        [$ticket, $message] = $payload;
        if ((int) $message->user_id === (int) $ticket->user_id) {
            return;
        }

        try {
            Redis::publish(SupportChat::REPLY_CHANNEL, json_encode([
                'user_id' => (int) $ticket->user_id,
                'message' => app(SupportChat::class)->agentMessage($ticket, $message),
            ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (\Throwable $failure) {
            Log::warning('Lemon support reply could not be pushed.', ['ticket_id' => $ticket->id, 'exception' => $failure::class]);
        }
    }
}
