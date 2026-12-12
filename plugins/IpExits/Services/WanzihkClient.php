<?php

namespace Plugin\IpExits\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * 简化接入 xside 同款 Wanzihk OpenAPI（采购 / 同步 / 库存）。
 */
class WanzihkClient
{
    public function __construct(
        private readonly string $userId,
        private readonly string $token,
        private readonly string $base = 'https://api.wanzihk.com/api/N1',
    ) {
    }

    public static function fromProvider(object $provider): self
    {
        return new self(
            (string) ($provider->user_id ?? ''),
            (string) ($provider->token ?? ''),
        );
    }

    public function inventory(string $product, string $business): array
    {
        return $this->call('OpenApiInventory', [
            'proxies_type' => $this->productType($product),
            'purpose_web' => $business,
        ]);
    }

    public function credit(): array
    {
        $data = $this->call('OpenApiCredit', [], timeout: 5);

        return [
            'currency' => 'USD',
            'balance_cents' => $this->creditCents($data['Limit'] ?? null),
            'used_cents' => $this->creditCents($data['Used'] ?? null),
        ];
    }

    public function purchase(string $product, string $business, string $city, int $days, int $count = 1): array
    {
        $response = $this->call('OpenApiPurchase', [
            'proxies_type' => $this->productType($product),
            'purpose_web' => $business,
            'city_name' => $city,
            'count' => $count,
            'udp_status' => true,
            'TimePeriod' => $days,
        ], true);

        return $response['NodeInfos'] ?? [];
    }

    public function syncList(string $product): array
    {
        $data = $this->call('OpenApiList', [
            'proxies_type' => $this->productType($product),
        ]);
        if (!is_array($data['results'] ?? null) || (int) ($data['count'] ?? -1) !== count($data['results'])) {
            throw new \RuntimeException('供应商库存响应不完整');
        }

        return $data['results'];
    }

    private function call(string $endpoint, array $extra, bool $includeEnvelope = false, int $timeout = 25): array
    {
        if ($this->userId === '' || $this->token === '') {
            throw new \RuntimeException('供应商账号未配置');
        }

        $body = array_merge([
            'UserId' => $this->userId,
            'Token' => $this->token,
        ], $extra);

        try {
            $response = Http::timeout($timeout)->post(rtrim($this->base, '/') . '/' . $endpoint, $body);
        } catch (ConnectionException $e) {
            throw new WanzihkRequestException('连接供应商超时或中断', previous: $e);
        }

        $json = $response->json();
        $code = filter_var($json['Code'] ?? null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);

        if (!$response->successful() || $code !== 1000) {
            $reason = match (true) {
                $code === WanzihkRequestException::INSUFFICIENT_CREDIT => '供应商额度不足',
                !$response->successful() => '供应商请求失败',
                $code === null => '供应商响应缺少有效错误码',
                default => '供应商拒绝请求',
            };
            $message = $this->safeMessage($json['Message'] ?? $json['Msg'] ?? $json['message'] ?? $json['msg'] ?? null);
            if ($message !== '' && $message !== $reason) {
                $reason .= ' · ' . $message;
            }

            throw new WanzihkRequestException($reason, $code, $response->status());
        }

        return $includeEnvelope ? $json : ($json['Data'] ?? []);
    }

    private function safeMessage(mixed $message): string
    {
        if (!is_string($message)) {
            return '';
        }

        $message = str_replace([$this->userId, $this->token], '[已隐藏]', $message);
        $message = preg_replace(
            '~((?:password|passwd|token|username|user[_-]?id|api[_-]?key|secret)\s*[:=]\s*)\S+~iu',
            '$1[已隐藏]',
            $message,
        ) ?? '';
        $message = preg_replace(
            '~https?://\S+|\b(?:\d{1,3}\.){3}\d{1,3}\b|[^\s@]+@[^\s@]+|[a-zA-Z0-9_+/=-]{24,}~u',
            '[已隐藏]',
            $message,
        ) ?? '';

        return Str::limit(Str::squish(strip_tags($message)), 200);
    }

    private function creditCents(mixed $amount): int
    {
        if (!is_numeric($amount)) {
            throw new \RuntimeException('供应商额度响应不完整');
        }

        $cents = round((float) $amount * 100);
        if (!is_finite($cents) || abs($cents) >= PHP_INT_MAX) {
            throw new \RuntimeException('供应商额度超出有效范围');
        }

        return (int) $cents;
    }

    private function productType(string $product): string
    {
        return match ($product) {
            'native' => 'Native',
            'broadcast' => 'Broadcast',
            default => throw new \InvalidArgumentException('不支持的供应商产品'),
        };
    }
}
