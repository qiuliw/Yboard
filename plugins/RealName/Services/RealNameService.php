<?php

namespace Plugin\RealName\Services;

use App\Models\Plugin;
use App\Models\User;
use App\Services\Plugin\HookManager;
use Illuminate\Support\Facades\DB;
use Plugin\RealName\Models\Identity;
use Plugin\RealName\Models\Pending;

class RealNameService
{
    public static function pluginConfig(): array
    {
        $plugin = Plugin::where('code', 'real_name')->first();
        if (!$plugin) {
            return [];
        }
        return is_array($plugin->config)
            ? $plugin->config
            : (json_decode((string) $plugin->config, true) ?: []);
    }

    public static function isEnabled(): bool
    {
        return (bool) (self::pluginConfig()['enabled'] ?? false);
    }

    public static function statusForUser(int $userId): array
    {
        $identity = Identity::where('panel_user_id', $userId)->first();

        return [
            'required' => self::isEnabled(),
            'verified' => $identity !== null,
            'real_name' => $identity?->real_name,
            'id_number_mask' => $identity?->id_number_mask,
            'verified_at' => $identity?->verified_at?->timestamp,
        ];
    }

    public static function completePending(Pending $pending): bool
    {
        $config = self::pluginConfig();
        $limit = max(1, (int) ($config['account_limit'] ?? 1));

        return DB::transaction(function () use ($pending, $limit) {
            $user = User::query()->lockForUpdate()->findOrFail($pending->panel_user_id);
            if (Identity::where('panel_user_id', $pending->panel_user_id)->exists()) {
                Pending::where('verify_id', $pending->verify_id)->delete();
                return true;
            }

            $used = Identity::where('id_number_hash', $pending->id_number_hash)->count();
            if ($used >= $limit) {
                throw new \RuntimeException('该身份证号已达到可绑定的账户上限');
            }

            Identity::create([
                'panel_user_id' => $pending->panel_user_id,
                'real_name' => $pending->real_name,
                'id_number_hash' => $pending->id_number_hash,
                'id_number_mask' => $pending->id_number_mask,
                'verified_at' => now(),
            ]);
            HookManager::call('real_name.verified', $user);
            Pending::where('verify_id', $pending->verify_id)->delete();

            return true;
        }, 3);
    }
}
