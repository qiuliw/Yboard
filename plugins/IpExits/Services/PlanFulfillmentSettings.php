<?php

namespace Plugin\IpExits\Services;

use App\Models\Plan;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Plugin\IpExits\Models\FulfillmentPolicy;
use Plugin\IpExits\Models\PlanOption;

class PlanFulfillmentSettings
{
    public function populate(Collection $plans): Collection
    {
        $bindings = PlanOption::whereIn('plan_id', $plans->modelKeys())
            ->pluck('fulfillment_policy_id', 'plan_id');
        foreach ($plans as $plan) {
            $plan->setAttribute('hooks', ['ip_fulfillment_policy_id' => $bindings->get($plan->id)]);
        }

        return $plans;
    }

    public function rules(array $rules): array
    {
        $rules['hooks.ip_fulfillment_policy_id'] = [
            'sometimes', 'nullable', 'integer', Rule::exists(FulfillmentPolicy::class, 'id'),
        ];
        return $rules;
    }

    public function save(array $payload): void
    {
        /** @var Plan $plan */
        [$plan, $hooks] = $payload;
        if (!array_key_exists('ip_fulfillment_policy_id', $hooks)) {
            return;
        }

        $policyId = $hooks['ip_fulfillment_policy_id'];
        if ($policyId === null) {
            PlanOption::whereKey($plan->id)->delete();
            return;
        }
        if (!FulfillmentPolicy::whereKey($policyId)->lockForUpdate()->first()) {
            throw ValidationException::withMessages(['hooks.ip_fulfillment_policy_id' => '请选择有效的 IP 管理策略']);
        }

        PlanOption::updateOrCreate(['plan_id' => $plan->id], ['fulfillment_policy_id' => $policyId]);
    }
}
