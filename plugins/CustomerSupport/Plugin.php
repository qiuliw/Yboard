<?php

namespace Plugin\CustomerSupport;

use App\Services\Plugin\AbstractPlugin;
use Plugin\CustomerSupport\Jobs\SendSupportNotification;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        // Jobs queued before the rename still use the original class name.
        $legacyJob = 'Plugin\\LemonSupport\\Jobs\\SendSupportNotification';
        if (!class_exists($legacyJob, false)) {
            class_alias(SendSupportNotification::class, $legacyJob);
        }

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
