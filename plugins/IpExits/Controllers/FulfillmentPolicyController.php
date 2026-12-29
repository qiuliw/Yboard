<?php

namespace Plugin\IpExits\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Plugin\IpExits\Models\FulfillmentPolicy;
use Plugin\IpExits\Models\PlanOption;
use Plugin\IpExits\Services\ProcurementService;

class FulfillmentPolicyController extends Controller
{
    public function index()
    {
        $policies = DB::table('ip_fulfillment_policies as policy')
            ->leftJoin('ip_exit_machines as egress', 'egress.id', '=', 'policy.egress_machine_id')
            ->orderBy('policy.name')
            ->get(['policy.id', 'policy.name', 'policy.mode', 'policy.source', 'egress.name as egress_name']);

        return $this->success($policies);
    }

    public function save(Request $request)
    {
        $random = $request->input('source') === FulfillmentPolicy::RANDOM_INVENTORY;
        $data = $request->validate([
            'id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:128'],
            'machine_id' => ['required', 'integer', Rule::exists('v2_server_machine', 'id')->where(
                fn ($query) => $query->whereNotNull('ip_ingress')
            )],
            'mode' => ['required', Rule::in([FulfillmentPolicy::MANUAL, FulfillmentPolicy::AUTOMATIC])],
            'source' => ['nullable', Rule::in([FulfillmentPolicy::PROCUREMENT, FulfillmentPolicy::RANDOM_INVENTORY])],
            'egress_machine_id' => ['exclude_unless:source,random_inventory', 'required', 'uuid', Rule::exists('ip_exit_machines', 'id')],
            'provider_id' => ['exclude_if:source,random_inventory', 'required', 'string', 'max:36', Rule::exists('ip_providers', 'id')->where(
                fn ($query) => $query->where('enabled', true)->whereIn('kind', array_keys(ProcurementService::PROVIDER_TYPES))
            )],
            'country' => ['nullable', 'string', 'max:8'],
            'city' => [Rule::requiredIf(!$random), 'nullable', 'string', 'max:128'],
            'days' => ['exclude_if:source,random_inventory', 'required', 'integer', 'min:1', 'max:366'],
            'product' => ['exclude_if:source,random_inventory', 'required', Rule::in(['native', 'broadcast'])],
            'business' => ['exclude_if:source,random_inventory', 'required', 'string', 'max:128'],
        ], [
            'machine_id.exists' => '请选择已配置端口池的接入服务器',
            'provider_id.exists' => '请选择已启用的供应商',
        ]);
        $data['country'] = isset($data['country']) ? strtoupper($data['country']) : null;

        $data['source'] ??= FulfillmentPolicy::PROCUREMENT;
        if ($random) {
            $data += ['provider_id' => null, 'days' => null, 'product' => 'native', 'business' => 'other'];
        } else {
            $data['egress_machine_id'] = null;
        }

        return DB::transaction(function () use ($data) {
            $policy = empty($data['id']) ? new FulfillmentPolicy()
                : FulfillmentPolicy::whereKey($data['id'])->lockForUpdate()->firstOrFail();
            $policy->fill($data);
            if ($policy->exists && $policy->isDirty(['source', 'egress_machine_id'])
                && DB::table('ip_requests')->where('policy_id', $policy->id)
                    ->whereIn('status', ['awaiting_payment', 'pending', 'paid', 'fulfilling'])->exists()) {
                return $this->fail([409, '策略还有未完成的订单，请处理完后再更换出口来源。']);
            }
            $policy->save();

            return $this->success($policy);
        });
    }

    public function delete(int $policyId)
    {
        return DB::transaction(function () use ($policyId) {
            $policy = FulfillmentPolicy::whereKey($policyId)->lockForUpdate()->firstOrFail();
            if (isset(PlanOption::policyPlanCounts()[$policyId])) {
                return $this->fail([409, '策略仍绑定套餐，请先在套餐编辑页解除绑定']);
            }
            if (DB::table('ip_requests')->where('policy_id', $policyId)->whereIn('status', ['awaiting_payment', 'pending', 'paid', 'fulfilling'])->exists()) {
                return $this->fail([409, '策略仍有关联的待履约订单']);
            }

            return $this->success($policy->delete());
        });
    }
}
