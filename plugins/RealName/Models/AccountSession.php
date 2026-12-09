<?php

namespace Plugin\RealName\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Sanctum\PersonalAccessToken;
use Plugin\RealName\Services\RealNameService;

/**
 * 登录会话上限：新建 token 后踢掉超出上限的最旧会话。
 */
class AccountSession extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';

    public static function limit(): int
    {
        return max(0, (int) (RealNameService::pluginConfig()['login_session_limit'] ?? 0));
    }

    protected function performInsert(Builder $query)
    {
        if ($this->tokenable_type !== (new User())->getMorphClass()) {
            return parent::performInsert($query);
        }

        return $this->getConnection()->transaction(function () use ($query) {
            if ($this->getConnection()->getDriverName() !== 'sqlite') {
                User::query()->select('id')->whereKey($this->tokenable_id)->lockForUpdate()->firstOrFail();
            }

            if (!parent::performInsert($query)) {
                return false;
            }

            $limit = self::limit();
            if ($limit <= 0) {
                return true;
            }

            $now = now();
            $sessions = $this->newQuery()
                ->where('tokenable_type', $this->tokenable_type)
                ->where('tokenable_id', $this->tokenable_id)
                ->where(fn ($active) => $active->whereNull('expires_at')->orWhere('expires_at', '>', $now));

            $minutes = (int) config('sanctum.expiration');
            if ($minutes > 0) {
                $sessions->where('created_at', '>', $now->copy()->subMinutes($minutes));
            }

            $oldestKept = (clone $sessions)->latest('id')->offset($limit - 1)->value('id');
            if ($oldestKept !== null) {
                $sessions->where('id', '<', $oldestKept)->delete();
            }

            return true;
        });
    }
}
