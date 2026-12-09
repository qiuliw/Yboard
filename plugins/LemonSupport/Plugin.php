<?php

namespace Plugin\LemonSupport;

use App\Services\Plugin\AbstractPlugin;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        $this->filter('websocket.protocols', [self::class, 'registerProtocol']);
        $this->filter('telegram.message.handle', [self::class, 'handleTelegramReply'], 5);
    }

    public static function registerProtocol(array $protocols): array
    {
        $protocols[SupportChat::BASE_PATH . '/ws'] = app(SupportWebSocket::class);

        return $protocols;
    }

    public static function handleTelegramReply(bool $handled, array $payload): bool
    {
        return app(SupportTelegram::class)->handleReply($handled, $payload);
    }
}
