<?php

namespace Plugin\RealName;

use App\Services\Plugin\AbstractPlugin;
use Laravel\Sanctum\Sanctum;
use Plugin\RealName\Models\AccountSession;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(AccountSession::class);
        $this->filter('guest_comm_config', [$this, 'injectRealNameConfig']);
    }

    public function injectRealNameConfig(array $data): array
    {
        $appUrl = rtrim((string) admin_setting('app_url', ''), '/');

        $data['realName'] = [
            'required' => (bool) $this->getConfig('enabled', false),
            'apiBaseUrl' => $appUrl !== '' ? $appUrl : null,
            'loginSessionLimit' => (int) $this->getConfig('login_session_limit', 0),
        ];

        return $data;
    }
}
