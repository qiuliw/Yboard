<?php

namespace Plugin\IpExits\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Plugin\IpExits\Services\EgressMachines;
use RuntimeException;

class EgressMachineController extends Controller
{
    public function deploy(Request $request, EgressMachines $machines)
    {
        $values = $request->validate([
            'name' => 'required|string|max:100',
            'host' => 'required|ipv4',
            'ssh_port' => 'required|integer|min:1|max:65535',
            'fingerprint' => 'required|string|regex:/^SHA256:[A-Za-z0-9+\/]{43}$/D',
            'password' => 'required|string|max:512',
        ]);

        try {
            return $this->success(['id' => $machines->deploy($values)]);
        } catch (RuntimeException $exception) {
            if ($exception::class === RuntimeException::class) {
                return $this->fail([409, $exception->getMessage()]);
            }
            Log::warning('Egress agent setup failed', ['type' => $exception::class]);
            return $this->fail([502, '无法连接出口机或安装代理，请检查 SSH 设置及系统日志。']);
        }
    }

    public function tasks(Request $request, string $machineId, EgressMachines $machines)
    {
        $values = $request->validate(['page' => 'nullable|integer|min:1']);
        return $this->success($machines->tasks($machineId, (int) ($values['page'] ?? 1)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function queue(Request $request, string $machineId, EgressMachines $machines)
    {
        $values = $request->validate([
            'action' => 'required|in:probe,reload,enable,enable_range,disable',
            'ip' => 'required_if:action,enable,disable|nullable|ipv4',
            'ranges' => 'required_if:action,enable_range|nullable|string|max:10000',
            'country' => 'required_if:action,enable,enable_range|nullable|regex:/^[A-Z]{2}$/D',
            'expires_at' => 'required_if:action,enable,enable_range|nullable|date_format:Y-m-d H:i:s|after:now',
        ]);
        try {
            return $this->success(['id' => $machines->queue($machineId, $values['action'], $values + ['operator_id' => $request->user()?->id])]);
        } catch (RuntimeException $exception) {
            return $this->fail([409, $exception::class === RuntimeException::class ? $exception->getMessage() : '出口任务创建失败。']);
        }
    }

    public function sync(Request $request, string $machineId, EgressMachines $machines)
    {
        $data = $request->validate([
            'status' => 'required|array:service_active,addresses,listeners',
            'status.service_active' => 'required|boolean',
            'status.addresses' => 'present|array|max:' . (EgressMachines::MAX_ADDRESSES + 32),
            'status.addresses.*' => 'ipv4',
            'status.listeners' => 'present|array|max:' . EgressMachines::MAX_ADDRESSES,
            'status.listeners.*' => 'ipv4',
            'result' => 'nullable|array:id,ok,error,checks,changed',
            'result.id' => 'required_with:result|uuid',
            'result.ok' => 'required_with:result|boolean',
            'result.error' => 'nullable|string|max:300',
            'result.changed' => 'nullable|boolean',
            'result.checks' => 'nullable|array|max:' . EgressMachines::MAX_ADDRESSES,
            'result.checks.*' => 'array:ok',
            'result.checks.*.ok' => 'required|boolean',
        ]);
        return $this->success($machines->sync($machineId, $request->bearerToken() ?? '', $data));
    }
}
