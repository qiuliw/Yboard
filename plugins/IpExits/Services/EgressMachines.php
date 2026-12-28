<?php

namespace Plugin\IpExits\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class EgressMachines
{
    public const MAX_ADDRESSES = 512;

    public function __construct(private EgressAgentInstaller $installer) {}

    public function deploy(array $values): string
    {
        $url = rtrim((string) (admin_setting('app_url') ?: config('app.url')), '/');
        if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_USER) || parse_url($url, PHP_URL_QUERY) || parse_url($url, PHP_URL_FRAGMENT)) {
            throw new RuntimeException('请先将面板站点地址设置为 HTTPS。');
        }

        $ssh = $this->installer->connect($values['host'], $values['ssh_port'], $values['fingerprint'], $values['password']);
        try {
            $endpoints = $this->installer->inspect($ssh);
            $token = Str::random(64);
            $id = DB::transaction(function () use ($values, $endpoints, $token) {
                $previous = DB::table('ip_exit_machines')->where('host', $values['host'])->lockForUpdate()->first();
                if ($previous && $previous->setup_status === 'installing' && now()->subMinutes(2)->lt($previous->updated_at)) {
                    throw new RuntimeException('该机器的代理仍在接入中。');
                }
                if ($previous && DB::table('ip_exit_machine_tasks')->where('machine_id', $previous->id)->where('status', 'pending')->exists()) {
                    throw new RuntimeException('请等待该机器的任务完成。');
                }
                $id = $previous->id ?? (string) Str::uuid();
                $fields = [
                    'host' => $values['host'], 'name' => $values['name'], 'ssh_port' => $values['ssh_port'],
                    'token_hash' => hash('sha256', $token), 'setup_status' => 'installing', 'updated_at' => now(),
                ];
                if ($previous) {
                    DB::table('ip_exit_machines')->where('id', $id)->update($fields);
                } else {
                    DB::table('ip_exit_machines')->insert($fields + ['id' => $id, 'created_at' => now()]);
                }

                $inventory = DB::table('ip_resources')->whereIn('public_ip', array_keys($endpoints))
                    ->whereIn('provider_id', DB::table('ip_providers')->where('kind', 'self_hosted')->select('id'))
                    ->lockForUpdate()->get();
                foreach ($inventory as $row) {
                    $point = $endpoints[$row->public_ip];
                    if (($row->egress_machine_id && $row->egress_machine_id !== $id) || $this->endpoint($row) != $point) {
                        throw new RuntimeException('现有出口与自营库存不匹配。');
                    }
                    DB::table('ip_resources')->where('id', $row->id)->update(['egress_machine_id' => $id]);
                }
                return $id;
            });
            try {
                $this->installer->install($ssh, $id, $token, $url);
            } catch (\Throwable $exception) {
                DB::table('ip_exit_machines')->where('id', $id)->update(['setup_status' => 'failed', 'updated_at' => now()]);
                throw $exception;
            }
            return $id;
        } finally {
            $ssh->disconnect();
        }
    }

    public function machines(): array
    {
        return DB::table('ip_exit_machines')->orderBy('name')->get(['id', 'name', 'host', 'ssh_port', 'setup_status', 'last_seen_at', 'agent_status'])
            ->map(function ($machine) {
                $machine->agent = json_decode($machine->agent_status ?? '{}', true);
                unset($machine->agent_status);
                $machine->online = $machine->setup_status === 'online' && $machine->last_seen_at
                    && now()->subSeconds(90)->lte($machine->last_seen_at);
                $machine->inventory = DB::table('ip_resources')->where('egress_machine_id', $machine->id)
                    ->orderBy('public_ip')->get(['public_ip', 'status', 'expires_at']);
                $machine->tasks = DB::table('ip_exit_machine_tasks')->where('machine_id', $machine->id)
                    ->latest('created_at')->limit(6)->get(['id', 'action', 'status', 'result', 'created_at', 'updated_at'])
                    ->map(function ($task) {
                        $task->result = json_decode($task->result ?? '{}', true);
                        return $task;
                    });
                return $machine;
            })->all();
    }

    public function tasks(string $machineId, int $page): array
    {
        abort_unless(DB::table('ip_exit_machines')->where('id', $machineId)->exists(), 404);
        $tasks = DB::table('ip_exit_machine_tasks')->where('machine_id', $machineId)
            ->latest('created_at')->orderByDesc('id')
            ->paginate(12, ['id', 'action', 'status', 'result', 'created_at', 'updated_at'], 'page', $page);

        return [
            'items' => $tasks->getCollection()->map(function ($task) {
                $task->result = json_decode($task->result ?? '{}', true);
                return $task;
            }),
            'page' => $tasks->currentPage(),
            'pages' => $tasks->lastPage(),
        ];
    }

    public function queue(string $machineId, string $action, array $options): string
    {
        return DB::transaction(function () use ($machineId, $action, $options) {
            $machine = DB::table('ip_exit_machines')->where('id', $machineId)->lockForUpdate()->first();
            if (!$machine || $machine->setup_status !== 'online' || !$machine->last_seen_at || now()->subSeconds(90)->gt($machine->last_seen_at)) {
                throw new RuntimeException('请等待出口代理上线。');
            }
            if (DB::table('ip_exit_machine_tasks')->where('machine_id', $machineId)->where('status', 'pending')->exists()) {
                throw new RuntimeException('该出口机已有任务正在执行。');
            }

            $payload = match ($action) {
                'enable', 'disable' => $this->prepareInventory($machine, $action, $options),
                'enable_range' => ['resources' => $this->prepareRange($machine, $options)],
                default => null,
            };
            $id = (string) Str::uuid();
            $audit = [
                'target' => array_intersect_key($options, array_flip(['ip', 'ranges', 'country', 'expires_at'])),
                'count' => count($payload['resources'] ?? ($payload ? [$payload] : [])),
                'operator_id' => $options['operator_id'] ?? null,
            ];
            DB::table('ip_exit_machine_tasks')->insert([
                'id' => $id, 'machine_id' => $machineId, 'action' => $action, 'status' => 'pending',
                'payload' => $payload ? Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)) : null,
                'result' => json_encode($audit, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return $id;
        });
    }

    public function sync(string $id, string $token, array $data): ?array
    {
        return DB::transaction(function () use ($id, $token, $data) {
            $machine = DB::table('ip_exit_machines')->where('id', $id)->lockForUpdate()->first();
            abort_unless($machine && $token !== '' && hash_equals($machine->token_hash, hash('sha256', $token)), 403);
            DB::table('ip_exit_machines')->where('id', $id)->update([
                'agent_status' => json_encode($data['status'], JSON_THROW_ON_ERROR),
                'setup_status' => 'online', 'last_seen_at' => now(), 'updated_at' => now(),
            ]);

            $task = DB::table('ip_exit_machine_tasks')->where('machine_id', $id)->where('status', 'pending')->first();
            if (!$task) {
                return null;
            }
            $payload = $task->payload ? json_decode(Crypt::decryptString($task->payload), true, flags: JSON_THROW_ON_ERROR) : null;
            $result = $data['result'] ?? null;
            if (($result['id'] ?? null) === $task->id) {
                $this->complete($task, $payload, $result, $data['status']['listeners']);
                return null;
            }
            $next = ['id' => $task->id, 'action' => $task->action, 'endpoint' => $payload['endpoint'] ?? null];
            if (isset($payload['resources'])) {
                $next['endpoints'] = array_column($payload['resources'], 'endpoint');
            }
            return $next;
        });
    }

    private function prepareRange(object $machine, array $options): array
    {
        $addresses = [];
        foreach (preg_split('/[,\r\n]+/', trim($options['ranges']), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            $parts = preg_split('/\s*[-–—]\s*/u', trim($entry));
            if (count($parts) > 2 || array_filter($parts, static fn ($part) =>
                !filter_var($part, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE))) {
                throw new RuntimeException('请输入公网 IPv4 地址或起止地址号段。');
            }
            $start = ip2long($parts[0]);
            $end = ip2long($parts[1] ?? $parts[0]);
            if ($end < $start || $end - $start >= self::MAX_ADDRESSES) {
                throw new RuntimeException('号段有误，单次最多导入 ' . self::MAX_ADDRESSES . ' 个地址。');
            }
            for ($ip = $start; $ip <= $end; $ip++) {
                $addresses[$ip] = long2ip($ip);
            }
            if (count($addresses) > self::MAX_ADDRESSES) {
                throw new RuntimeException('单次最多导入 ' . self::MAX_ADDRESSES . ' 个地址。');
            }
        }

        $agent = json_decode($machine->agent_status ?? '{}', true);
        $missing = array_diff($addresses, $agent['addresses'] ?? []);
        if (!$addresses || $missing) {
            throw new RuntimeException($missing ? reset($missing) . ' 尚未配置在这台出口机的网卡上。' : '请输入要导入的 IP。');
        }
        if (count(array_unique(array_merge($agent['listeners'] ?? [], $addresses))) > self::MAX_ADDRESSES) {
            throw new RuntimeException('这台机器的出口数量已达到上限。');
        }

        return array_values(array_map(fn ($ip) =>
            $this->prepareInventory($machine, 'enable', ['ip' => $ip] + $options), $addresses));
    }

    private function prepareInventory(object $machine, string $action, array $options): array
    {
        $ip = $options['ip'];
        $agent = json_decode($machine->agent_status ?? '{}', true);
        if (!in_array($ip, $agent['addresses'] ?? [], true)) {
            throw new RuntimeException('该公网 IP 尚未配置到这台出口机的网卡。');
        }
        $resource = DB::table('ip_resources')->where('public_ip', $ip)->lockForUpdate()->first();
        if ($resource && ($resource->egress_machine_id !== $machine->id || $resource->user_id || $resource->purchase_request_id
            || DB::table('ip_exit_links')->where('resource_id', $resource->id)->exists()
            || !in_array($resource->status, ['available', 'unavailable', 'expired'], true))) {
            throw new RuntimeException('请先解除该 IP 的订阅分配，或检查它是否属于这台出口机。');
        }
        if ($action === 'disable' && !$resource) {
            throw new RuntimeException('该 IP 尚未录入自营库存。');
        }
        $id = $resource->id ?? (string) Str::uuid();
        $endpoint = $resource ? $this->endpoint($resource) : [
            'host' => $ip, 'port' => EgressAgentInstaller::PORT, 'username' => 'yboard',
            'password' => Str::random(48),
        ];
        $fields = ['status' => 'reserved', 'updated_at' => now()];
        if ($resource) {
            DB::table('ip_resources')->where('id', $id)->update($fields);
        } else {
            $provider = DB::table('ip_providers')->where('kind', 'self_hosted')->where('name', '自营库存')->lockForUpdate()->first();
            if (!$provider) {
                $providerId = (string) Str::uuid();
                DB::table('ip_providers')->insert(['id' => $providerId, 'kind' => 'self_hosted', 'name' => '自营库存',
                    'enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('ip_resources')->insert($fields + [
                'id' => $id, 'egress_machine_id' => $machine->id, 'public_ip' => $ip, 'external_id' => $ip,
                'provider_id' => $provider->id ?? $providerId, 'protocol' => 'socks5',
                'meta' => json_encode(['endpoint' => Crypt::encryptString(json_encode($endpoint, JSON_THROW_ON_ERROR))], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }

        return [
            'resource_id' => $id, 'endpoint' => $endpoint, 'old_status' => $resource->status ?? 'unavailable',
            'country' => $options['country'] ?? null, 'expires_at' => $options['expires_at'] ?? null,
        ];
    }

    private function complete(object $task, ?array $payload, array $result, array $listeners): void
    {
        $resources = $payload['resources'] ?? ($payload ? [$payload] : []);
        $enable = $task->action !== 'disable';
        $verified = !$resources && $result['ok'] && !in_array(false, array_column($result['checks'] ?? [], 'ok'), true);
        $passed = 0;
        foreach ($resources as $resource) {
            $ip = $resource['endpoint']['host'];
            $ok = $result['ok'] && ($enable
                ? ($result['checks'][$ip]['ok'] ?? false) && in_array($ip, $listeners, true)
                : !in_array($ip, $listeners, true));
            $fields = ['status' => $resource['old_status'], 'updated_at' => now()];
            if ($ok && $enable) {
                $fields = array_replace($fields, ['status' => 'available', 'country' => $resource['country'],
                    'expires_at' => $resource['expires_at']]);
            } elseif ($ok) {
                $fields['status'] = 'unavailable';
            } elseif ($task->action === 'enable_range' && $result['ok']) {
                $fields['status'] = 'unavailable';
            }
            $passed += (int) $ok;
            DB::table('ip_resources')->where('id', $resource['resource_id'])->where('status', 'reserved')->update($fields);
        }
        $status = match (true) {
            $verified || ($resources && $passed === count($resources)) => 'completed',
            $passed > 0 => 'partial',
            default => 'failed',
        };
        DB::table('ip_exit_machine_tasks')->where('id', $task->id)->update([
            'status' => $status, 'payload' => null,
            'result' => json_encode(json_decode($task->result ?? '{}', true) + $result, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
    }

    private function endpoint(object $resource): array
    {
        return json_decode(Crypt::decryptString(json_decode($resource->meta, true, flags: JSON_THROW_ON_ERROR)['endpoint']),
            true, flags: JSON_THROW_ON_ERROR);
    }
}
