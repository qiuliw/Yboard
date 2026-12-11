<?php

namespace Plugin\RealName\Controllers;

use App\Http\Controllers\Controller;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Plugin\RealName\Models\Pending;
use Plugin\RealName\Services\AlipayClient;
use Plugin\RealName\Services\RealNameService;

class GuestController extends Controller
{
    public function certify(Request $request)
    {
        try {
            $pending = $this->resolvePending($request);
            $mobile = $request->boolean('mobile')
                || $request->header('Sec-CH-UA-Mobile') === '?1'
                || preg_match('/Android|iPhone|iPad|iPod|Mobile|AlipayClient/i', $request->userAgent() ?? '') === 1;
            $headers = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];
            if (!$mobile) {
                $path = '/api/v1/guest/realName/certify';
                $appUrl = rtrim((string) admin_setting('app_url', ''), '/');
                $scanUrl = ($appUrl !== '' ? $appUrl . $path : url($path))
                    . '?' . http_build_query(['state' => $pending->oauth_state, 'mobile' => 1]);
                $writer = new Writer(new ImageRenderer(new RendererStyle(240), new SvgImageBackEnd()));

                return response()->view('client.real-name-qr', [
                    'qrCode' => base64_encode($writer->writeString($scanUrl)),
                ], 200, $headers);
            }
            $config = RealNameService::pluginConfig();
            $client = AlipayClient::fromPluginConfig($config);
            $returnUrl = $this->callbackUrl($config, $pending->oauth_state);
            $url = $client->certifyUrl($pending->verify_id, $returnUrl);

            return redirect()->away($url, 302, $headers);
        } catch (\Throwable $e) {
            return $this->htmlPage(false, $e->getMessage());
        }
    }

    public function callback(Request $request)
    {
        try {
            $pending = $this->resolvePending($request);
            $client = AlipayClient::fromPluginConfig(RealNameService::pluginConfig());
            if (!$client->queryPassed($pending->verify_id)) {
                return $this->htmlPage(false, '尚未通过支付宝人脸认证，请返回客户端查看状态或重新发起。');
            }
            RealNameService::completePending($pending);

            return $this->htmlPage(true, '实名认证成功，请返回客户端继续操作。');
        } catch (\Throwable $e) {
            return $this->htmlPage(false, $e->getMessage());
        }
    }

    private function resolvePending(Request $request): Pending
    {
        $state = (string) $request->query('state', '');
        if ($state === '' || !Str::isUuid($state)) {
            throw new \RuntimeException('认证会话无效，请返回客户端重新发起。');
        }

        $pending = Pending::where('oauth_state', $state)
            ->where('expires_at', '>', now())
            ->first();
        if (!$pending) {
            throw new \RuntimeException('认证会话已过期或已完成，请返回客户端查看状态或重新发起。');
        }

        $certifyId = $request->query('certify_id');
        if ($certifyId && $certifyId !== $pending->verify_id) {
            throw new \RuntimeException('认证会话不匹配，请返回客户端重新发起。');
        }

        return $pending;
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

    private function htmlPage(bool $ok, string $message)
    {
        $title = $ok ? '认证成功' : '认证未完成';
        $color = $ok ? '#0a7' : '#c33';
        $safe = e($message);

        return response(
            "<!DOCTYPE html><html><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\"><title>{$title}</title></head>"
            . "<body style=\"font-family:-apple-system,BlinkMacSystemFont,sans-serif;padding:24px;color:{$color}\">"
            . "<p>{$safe}</p></body></html>",
            200,
            ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']
        );
    }
}
