<?php

namespace Plugin\CustomerSupport;

use App\Models\Plugin;
use App\Models\User;
use App\WebSocket\WebSocketProtocol;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;

class SupportWebSocket implements WebSocketProtocol
{
    /** @var array<int, array<int, TcpConnection>> */
    private array $subscribers = [];

    public function __construct(private SupportChat $chat)
    {
    }

    public function onOpen(TcpConnection $connection): void
    {
        $connection->context->supportAuthTimer = Timer::add(10, function () use ($connection) {
            $this->disconnect($connection, '认证超时。');
        }, [], false);
    }

    public function onMessage(TcpConnection $connection, string $data): void
    {
        if (strlen($data) > 16384) {
            $this->disconnect($connection, '消息过长。');
            return;
        }

        $input = json_decode($data, true);
        if (!is_array($input) || !is_string($input['type'] ?? null)) {
            $this->emit($connection, 'error', ['message' => '消息格式无效。']);
            return;
        }

        try {
            if ($input['type'] === 'auth' && !isset($connection->context->supportUserId)) {
                $this->authenticate($connection, $input['token'] ?? null);
                return;
            }

            $user = $this->authenticatedUser($connection);
            if (!$user) {
                $this->disconnect($connection, '会话无效或已过期。');
                return;
            }

            match ($input['type']) {
                'ping' => $this->emit($connection, 'pong', ['timestamp' => $input['timestamp'] ?? null]),
                'message', 'message_with_attachments' => $this->sendMessage($connection, $user, $input),
                'mark_read' => $this->emit($connection, 'marked_read', ['message_ids' => $this->chat->markRead($user, $input)]),
                default => $this->emit($connection, 'error', ['message' => '未知消息类型。']),
            };
        } catch (ValidationException $failure) {
            $this->emit($connection, 'error', ['message' => $failure->validator->errors()->first()]);
        } catch (HttpExceptionInterface $failure) {
            $this->emit($connection, 'error', ['message' => $failure->getMessage()]);
        } catch (\Throwable $failure) {
            Log::warning('Lemon support socket request failed.', ['exception' => $failure::class]);
            $this->emit($connection, 'error', ['message' => '处理失败，请稍后重试。']);
        }
    }

    public function onClose(TcpConnection $connection): void
    {
        $this->clearAuthTimer($connection);
        $userId = $connection->context->supportUserId ?? null;
        if ($userId !== null) {
            unset($this->subscribers[$userId][$connection->id]);
            if (empty($this->subscribers[$userId])) {
                unset($this->subscribers[$userId]);
            }
        }
    }

    public function subscriptions(): array
    {
        return [SupportChat::REPLY_CHANNEL => $this->forwardReply(...)];
    }

    public function forwardReply(string $data): void
    {
        $payload = json_decode($data, true);
        if (!is_array($payload) || !is_int($payload['user_id'] ?? null) || !is_array($payload['message'] ?? null)) {
            return;
        }

        foreach ($this->subscribers[$payload['user_id']] ?? [] as $connection) {
            if ($this->authenticatedUser($connection)) {
                $this->emit($connection, 'new_message', ['message' => $payload['message']]);
            } else {
                $this->disconnect($connection, '会话无效或已过期。');
            }
        }
    }

    private function authenticate(TcpConnection $connection, mixed $input): void
    {
        $model = Sanctum::$personalAccessTokenModel;
        $token = is_string($input) && preg_match('/^(?:Bearer\s+)?([^\s]+)$/iD', trim($input), $match)
            ? $model::findToken($match[1])
            : null;
        $user = $this->isEnabled() ? $this->activeTokenUser($token) : null;
        if (!$user) {
            $this->disconnect($connection, '会话无效或已过期。');
            return;
        }

        $this->clearAuthTimer($connection);
        $connection->context->supportUserId = (int) $user->id;
        $connection->context->supportTokenId = $token->getKey();
        $this->subscribers[$user->id][$connection->id] = $connection;
        $this->emit($connection, 'connection_established');
    }

    private function authenticatedUser(TcpConnection $connection): ?User
    {
        $id = $connection->context->supportTokenId ?? null;
        if ($id === null || !$this->isEnabled()) {
            return null;
        }

        $model = Sanctum::$personalAccessTokenModel;
        $user = $this->activeTokenUser($model::find($id));

        return $user && (int) $user->id === $connection->context->supportUserId ? $user : null;
    }

    private function isEnabled(): bool
    {
        return Plugin::where('code', 'customer_support')->where('is_enabled', true)->exists();
    }

    private function activeTokenUser(?PersonalAccessToken $token): ?User
    {
        $minutes = (int) config('sanctum.expiration');
        if (!$token || $token->expires_at?->isPast()
            || ($minutes > 0 && $token->created_at->lte(now()->subMinutes($minutes)))) {
            return null;
        }

        $user = $token->tokenable;

        return $user instanceof User && !$user->banned ? $user : null;
    }

    private function sendMessage(TcpConnection $connection, User $user, array $input): void
    {
        $key = 'lemon-support:socket:send:' . $user->id;
        abort_if(RateLimiter::tooManyAttempts($key, 60), 429, '发送过于频繁。');
        RateLimiter::hit($key);
        $this->emit($connection, 'message_sent', ['message' => $this->chat->send($user, $input)]);
    }

    private function clearAuthTimer(TcpConnection $connection): void
    {
        if (isset($connection->context->supportAuthTimer)) {
            Timer::del($connection->context->supportAuthTimer);
            unset($connection->context->supportAuthTimer);
        }
    }

    private function emit(TcpConnection $connection, string $type, array $payload = []): void
    {
        $connection->send(json_encode(['type' => $type] + $payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function disconnect(TcpConnection $connection, string $message): void
    {
        $this->clearAuthTimer($connection);
        $connection->close(json_encode(['type' => 'error', 'message' => $message]));
    }
}
