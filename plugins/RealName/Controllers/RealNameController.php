<?php

namespace Plugin\RealName\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Plugin\RealName\Models\Identity;
use Plugin\RealName\Models\Pending;
use Plugin\RealName\Services\AlipayClient;
use Plugin\RealName\Services\AlipayProviderException;
use Plugin\RealName\Services\IdentityHelper;
use Plugin\RealName\Services\RealNameService;

class RealNameController extends Controller
{
    public function status(Request $request)
    {
        $userId = (int) $request->user()->id;
        $this->reconcilePending($userId);

        return $this->success(RealNameService::statusForUser($userId));
    }

    public function preconsult(Request $request)
    {
        $request->validate([
            'real_name' => 'required|string|max:64',
            'cert_no' => 'required|string|max:32',
        ]);

        if (!RealNameService::isEnabled()) {
            return $this->fail([422, '实名认证未启用']);
        }

        try {
            [$name, $cert] = IdentityHelper::normalize(
                (string) $request->input('real_name'),
                (string) $request->input('cert_no')
            );
        } catch (\InvalidArgumentException $e) {
            return $this->fail([422, $e->getMessage()]);
        }

        $userId = (int) $request->user()->id;
        if (Identity::where('panel_user_id', $userId)->exists()) {
            return $this->success(['verified' => true]);
        }

        $config = RealNameService::pluginConfig();
        try {
            $client = AlipayClient::fromPluginConfig($config);
        } catch (\Throwable $e) {
            return $this->fail([503, '实名认证尚未配置完成']);
        }

        $hash = IdentityHelper::hash($cert);
        $limit = max(1, (int) ($config['account_limit'] ?? 1));
        if (Identity::where('id_number_hash', $hash)->count() >= $limit) {
            return $this->fail([409, '该身份证号已达到可绑定的账户上限']);
        }

        $recent = Pending::where('panel_user_id', $userId)
            ->where('created_at', '>', now()->subSeconds(30))
            ->exists();
        if ($recent) {
            return $this->fail([429, '请稍后再发起实名认证']);
        }

        $oauthState = (string) Str::uuid();
        $returnUrl = $this->callbackUrl($config, $oauthState);

        try {
            $verifyId = $client->initialize($name, $cert, $returnUrl);
        } catch (AlipayProviderException $e) {
            return $this->fail([502, $e->getMessage()]);
        } catch (\Throwable $e) {
            return $this->fail([502, '支付宝人脸认证服务暂不可用，请稍后重试或联系管理员']);
        }

        Pending::where('panel_user_id', $userId)->delete();
        Pending::where('expires_at', '<=', now())->delete();
        Pending::create([
            'verify_id' => $verifyId,
            'panel_user_id' => $userId,
            'oauth_state' => $oauthState,
            'real_name' => $name,
            'id_number_hash' => $hash,
            'id_number_mask' => IdentityHelper::mask($cert),
            'created_at' => now(),
            'expires_at' => now()->addHours(2),
        ]);

        $appUrl = rtrim((string) admin_setting('app_url', ''), '/');
        $authUrl = $appUrl . '/api/v1/guest/realName/certify?state=' . urlencode($oauthState);

        return $this->success([
            'verify_id' => $verifyId,
            'auth_url' => $authUrl,
        ]);
    }

    private function callbackUrl(array $config, string $state): string
    {
        $base = trim((string) ($config['redirect_uri'] ?? ''));
        if ($base === '') {
            $appUrl = rtrim((string) admin_setting('app_url', ''), '/');
            $base = $appUrl . '/api/v1/guest/realName/callback';
        }
        $sep = str_contains($base, '?') ? '&' : '?';

        return $base . $sep . 'state=' . urlencode($state);
    }

    private function reconcilePending(int $userId): void
    {
        if (Identity::where('panel_user_id', $userId)->exists()) {
            return;
        }
        $pending = Pending::where('panel_user_id', $userId)
            ->where('expires_at', '>', now())
            ->first();
        if (!$pending) {
            return;
        }

        try {
            $client = AlipayClient::fromPluginConfig(RealNameService::pluginConfig());
            if (!$client->queryPassed($pending->verify_id)) {
                return;
            }
            RealNameService::completePending($pending);
        } catch (\Throwable $e) {
            // status 接口静默调和，失败不影响返回
        }
    }
}
