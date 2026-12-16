<?php

namespace Plugin\IpExits\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\ServerMachine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IngressServerController extends Controller
{
    public function save(Request $request, int $machineId)
    {
        $data = $request->validate([
            'host' => 'required|string|max:253',
            'port_start' => 'required|integer|min:1|max:65535',
            'port_end' => 'required|integer|gte:port_start|max:65535',
            'listen_start' => 'nullable|integer|min:1|max:65535',
        ]);
        $host = strtolower($data['host']);
        $start = (int) $data['port_start'];
        $end = (int) $data['port_end'];
        $listen = (int) ($data['listen_start'] ?? $start);
        if (!filter_var($host, FILTER_VALIDATE_IP) && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw ValidationException::withMessages(['host' => '请输入有效的 IP 地址或域名']);
        }
        if ($listen + $end - $start > 65535) {
            throw ValidationException::withMessages(['listen_start' => '后端端口范围不能超过 65535']);
        }

        return DB::transaction(function () use ($machineId, $host, $start, $end, $listen) {
            $machines = ServerMachine::orderBy('id')->lockForUpdate()->get(['id', 'ip_ingress']);
            $machine = $machines->find($machineId);
            abort_unless($machine, 404);

            foreach ($machines as $other) {
                $profile = $other->ip_ingress;
                if ($other->id === $machineId || strtolower($profile['host'] ?? '') !== $host) {
                    continue;
                }
                $range = explode('-', (string) $profile['port'], 2);
                if ($start <= (int) end($range) && $end >= (int) $range[0]) {
                    throw ValidationException::withMessages(['port_end' => '这个对外地址的端口范围与另一台服务器重叠']);
                }
            }

            $defaults = [
                'type' => Server::TYPE_VMESS,
                'rate' => 1,
                'protocol_settings' => ['network' => 'tcp', 'tls' => 0, 'network_settings' => ['acceptProxyProtocol' => true]],
            ];
            $machine->ip_ingress = array_replace($machine->ip_ingress ?? $defaults, [
                'host' => $host, 'port' => "$start-$end", 'server_port' => $listen,
            ]);
            $machine->save();

            return $this->success(true);
        }, 3);
    }
}
