<?php

namespace Plugin\RealName;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\Plugin\AbstractPlugin;
use App\Services\UserService;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Sanctum\Sanctum;
use Plugin\RealName\Models\AccountSession;
use Plugin\RealName\Models\Identity;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(AccountSession::class);
        $this->filter('guest_comm_config', [$this, 'injectRealNameConfig']);
        $this->filter('admin.user.fetch.query', fn (Builder $users) => $users->addSelect([
            'real_name_verified' => Identity::query()
                ->selectRaw('count(*)')
                ->whereColumn('panel_user_id', $users->getModel()->qualifyColumn('id')),
        ])->withCasts(['real_name_verified' => 'boolean']));

        if ($this->getConfig('enabled', false) && $this->getConfig('require_purchase_verification', false)) {
            $this->listen('order.create.before', $this->requireVerifiedBuyer(...));
        }

        if ($this->getConfig('enabled', false) && $this->getConfig('trial_on_verification', false)) {
            $this->filter('user.trial.on_registration', fn (bool $enabled): bool => false);
            $this->listen('real_name.verified', fn (User $user) => app(UserService::class)->grantTryOutPlan($user));
        }
    }

    private function requireVerifiedBuyer(array $purchase): void
    {
        [$user] = $purchase;
        if (!Identity::query()->whereKey($user->id)->exists()) {
            throw new ApiException('请先完成实名认证再购买套餐', 403, ['reason' => 'real_name_required']);
        }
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
