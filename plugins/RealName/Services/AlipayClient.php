<?php

namespace Plugin\RealName\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AlipayClient
{
    private string $appId;
    private string $privateKey;
    private string $publicKey;
    private string $gateway = 'https://openapi.alipay.com/gateway.do';

    public function __construct(string $appId, string $privateKey, string $publicKey)
    {
        if (trim($appId) === '') {
            throw new \RuntimeException('实名认证未配置支付宝应用参数');
        }
        $this->appId = $appId;
        $this->privateKey = $this->normalizePrivateKey($privateKey);
        $this->publicKey = $this->normalizePublicKey($publicKey);
    }

    public static function fromPluginConfig(array $config): self
    {
        return new self(
            (string) ($config['app_id'] ?? ''),
            (string) ($config['private_key'] ?? ''),
            (string) ($config['public_key'] ?? ''),
        );
    }

    public function initialize(string $name, string $cert, string $returnUrl): string
    {
        $data = $this->request('alipay.user.certify.open.initialize', [
            'outer_order_no' => 'YB' . str_replace('-', '', (string) Str::uuid()),
            'biz_code' => 'FACE',
            'identity_param' => [
                'identity_type' => 'CERT_INFO',
                'cert_type' => 'IDENTITY_CARD',
                'cert_name' => $name,
                'cert_no' => $cert,
            ],
            'merchant_config' => [
                'return_url' => $returnUrl,
            ],
        ]);

        $certifyId = $data['certify_id'] ?? null;
        if (!is_string($certifyId) || $certifyId === '') {
            throw new \RuntimeException('支付宝未返回 certify_id');
        }

        return $certifyId;
    }

    public function certifyUrl(string $certifyId, string $returnUrl): string
    {
        $params = $this->commonParams('alipay.user.certify.open.certify', [
            'certify_id' => $certifyId,
        ]);
        $params['return_url'] = $returnUrl;
        $params['sign'] = $this->sign($this->canonical($params));

        return $this->gateway . '?' . http_build_query($params);
    }

    public function queryPassed(string $certifyId): bool
    {
        $data = $this->request('alipay.user.certify.open.query', [
            'certify_id' => $certifyId,
        ]);

        return ($data['passed'] ?? null) === 'T';
    }

    private function request(string $method, array $biz): array
    {
        $params = $this->commonParams($method, $biz);
        $params['sign'] = $this->sign($this->canonical($params));

        $response = Http::asForm()
            // Alipay selects the response encoding from the URL query.
            ->withQueryParameters(['charset' => $params['charset']])
            ->timeout(20)
            ->post($this->gateway, array_diff_key($params, ['charset' => true]));

        if (!$response->successful()) {
            throw new \RuntimeException('支付宝服务暂不可用');
        }

        $payload = $response->json();
        if (!is_array($payload)) {
            throw new \RuntimeException('支付宝响应格式错误');
        }

        $key = str_replace('.', '_', $method) . '_response';
        $data = $payload[$key] ?? $payload['error_response'] ?? null;
        if (!is_array($data)) {
            throw new \RuntimeException('支付宝请求未成功');
        }
        if (($data['code'] ?? null) !== '10000') {
            $safeCode = static fn ($value): string => is_scalar($value) && preg_match('/^[a-zA-Z0-9._-]{1,90}$/D', (string) $value)
                ? (string) $value : 'unknown';
            $code = $safeCode($data['code'] ?? null);
            $subCode = $safeCode($data['sub_code'] ?? null);
            Log::warning('Alipay real-name request rejected', [
                'method' => $method,
                'code' => $code,
                'sub_code' => $subCode,
            ]);
            throw new AlipayProviderException($code, $subCode);
        }

        $sign = $payload['sign'] ?? null;
        if (is_string($sign) && $sign !== '') {
            $raw = $response->body();
            // 响应签名校验：取 response 段原文；失败时不阻断主流程但记录
            if (!$this->verifyResponseSegment($raw, $key, $sign)) {
                \Log::warning('alipay response signature verify failed', ['method' => $method]);
            }
        }

        return $data;
    }

    private function commonParams(string $method, array $biz): array
    {
        return [
            'app_id' => $this->appId,
            'method' => $method,
            'charset' => 'utf-8',
            'sign_type' => 'RSA2',
            'timestamp' => now('Asia/Shanghai')->format('Y-m-d H:i:s'),
            'version' => '1.0',
            'format' => 'JSON',
            'biz_content' => json_encode($biz, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function canonical(array $params): string
    {
        ksort($params);
        $parts = [];
        foreach ($params as $key => $value) {
            if ($key === 'sign' || $value === '' || $value === null) {
                continue;
            }
            $parts[] = $key . '=' . $value;
        }
        return implode('&', $parts);
    }

    private function sign(string $data): string
    {
        $key = openssl_pkey_get_private($this->privateKey);
        if ($key === false) {
            throw new \RuntimeException('支付宝应用私钥格式错误');
        }
        $signature = '';
        if (!openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('支付宝请求签名失败');
        }

        return base64_encode($signature);
    }

    private function verifyResponseSegment(string $body, string $responseKey, string $sign): bool
    {
        $needle = '"' . $responseKey . '"';
        $start = strpos($body, $needle);
        if ($start === false) {
            return false;
        }
        $start = strpos($body, '{', $start);
        if ($start === false) {
            return false;
        }
        $depth = 0;
        $end = $start;
        $len = strlen($body);
        for ($i = $start; $i < $len; $i++) {
            $ch = $body[$i];
            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    $end = $i;
                    break;
                }
            }
        }
        $segment = substr($body, $start, $end - $start + 1);
        $public = openssl_pkey_get_public($this->publicKey);
        if ($public === false) {
            return false;
        }

        return openssl_verify($segment, base64_decode($sign), $public, OPENSSL_ALGO_SHA256) === 1;
    }

    private function normalizePrivateKey(string $value): string
    {
        $value = trim(str_replace('\\n', "\n", $value));
        if (str_contains($value, '-----BEGIN')) {
            return $value;
        }
        $value = preg_replace('/\s+/', '', $value) ?? $value;
        $chunks = chunk_split($value, 64, "\n");

        return "-----BEGIN RSA PRIVATE KEY-----\n" . $chunks . "-----END RSA PRIVATE KEY-----";
    }

    private function normalizePublicKey(string $value): string
    {
        $value = trim(str_replace('\\n', "\n", $value));
        if (str_contains($value, '-----BEGIN')) {
            return $value;
        }
        $value = preg_replace('/\s+/', '', $value) ?? $value;
        $chunks = chunk_split($value, 64, "\n");

        return "-----BEGIN PUBLIC KEY-----\n" . $chunks . "-----END PUBLIC KEY-----";
    }
}
