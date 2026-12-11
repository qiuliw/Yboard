<?php

namespace Plugin\IpExits\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Plugin\IpExits\Models\FulfillmentPolicy;
use Plugin\IpExits\Services\ProcurementService;

class FulfillmentPolicyController extends Controller
{
    public function index()
    {
        return $this->success(FulfillmentPolicy::orderBy('name')->get(['id', 'name', 'mode']));
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:128'],
            'server_id' => ['required', 'integer', Rule::exists('v2_server', 'id')->where(
                fn ($query) => $query->whereNotIn('id', DB::table('ip_exit_links')->select('node_id'))
            )],
            'mode' => ['required', Rule::in([FulfillmentPolicy::MANUAL, FulfillmentPolicy::AUTOMATIC])],
            'provider_id' => ['required', 'string', 'max:36', Rule::exists('ip_providers', 'id')->where(
                fn ($query) => $query->where('enabled', true)->whereIn('kind', array_keys(ProcurementService::PROVIDER_TYPES))
            )],
            'country' => ['nullable', 'string', 'max:8'],
            'city' => ['required', 'string', 'max:128'],
            'days' => ['required', 'integer', 'min:1', 'max:366'],
            'product' => ['required', Rule::in(['native', 'broadcast'])],
            'business' => ['required', 'string', 'max:128'],
        ], [
            'server_id.exists' => '请选择节点管理里的普通节点',
            'provider_id.exists' => '请选择已启用的供应商',
        ]);
        $data['country'] = isset($data['country']) ? strtoupper($data['country']) : null;

        return DB::transaction(function () use ($data) {
            $policy = empty($data['id']) ? new FulfillmentPolicy()
                : FulfillmentPolicy::whereKey($data['id'])->lockForUpdate()->firstOrFail();
            $policy->fill($data)->save();

            return $this->success($policy);
        });
    }

    public function delete(int $policyId)
    {
        return DB::transaction(function () use ($policyId) {
            $policy = FulfillmentPolicy::whereKey($policyId)->lockForUpdate()->firstOrFail();
            if ($policy->planOptions()->exists()) {
                return $this->fail([409, '策略仍绑定套餐，请先在套餐编辑页解除绑定']);
            }
            if (DB::table('ip_requests')->where('policy_id', $policyId)->whereIn('status', ['awaiting_payment', 'pending', 'paid', 'fulfilling'])->exists()) {
                return $this->fail([409, '策略仍有关联的待履约订单']);
            }

            return $this->success($policy->delete());
        });
    }
}
