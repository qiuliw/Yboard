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
    private const COUNTRY_NAMES = [
        'AU' => '澳大利亚', 'CA' => '加拿大', 'DE' => '德国', 'FR' => '法国',
        'GB' => '英国', 'HK' => '香港', 'JP' => '日本', 'KR' => '韩国',
        'MY' => '马来西亚', 'SG' => '新加坡', 'TW' => '台湾', 'US' => '美国',
    ];

    public function populate(Collection $plans): Collection
    {
        $bindings = PlanOption::whereIn('plan_id', $plans->modelKeys())
            ->get()->keyBy('plan_id');
        foreach ($plans as $plan) {
            $binding = $bindings->get($plan->id);
            $plan->setAttribute('hooks', [
                'ip_fulfillment_policy_id' => $binding?->fulfillment_policy_id,
                'ip_countries' => $binding?->countries ?? [],
            ]);
        }

        return $plans;
    }

    public function populatePublic(Collection $plans): Collection
    {
        $bindings = PlanOption::whereIn('plan_id', $plans->modelKeys())->get()->keyBy('plan_id');
        foreach ($plans as $plan) {
            $countries = $bindings->get($plan->id)?->countries ?? [];
            if ($countries) {
                $plan->setAttribute('ip_countries', array_map(fn ($country) => [
                    'code' => $country['code'],
                    'name' => $country['name'] ?? self::COUNTRY_NAMES[$country['code']] ?? $country['code'],
                ], $countries));
            }
        }

        return $plans;
    }

    public function rules(array $rules): array
    {
        $rules['hooks.ip_fulfillment_policy_id'] = [
            'sometimes', 'nullable', 'integer', Rule::exists(FulfillmentPolicy::class, 'id'),
        ];
        $rules['hooks.ip_countries'] = ['sometimes', 'array', 'max:50'];
        $rules['hooks.ip_countries.*'] = ['array:code,name,city'];
        $rules['hooks.ip_countries.*.code'] = ['required', 'string', 'regex:/^[A-Z]{2}$/D', 'distinct'];
        $rules['hooks.ip_countries.*.name'] = ['nullable', 'string', 'max:64'];
        $rules['hooks.ip_countries.*.city'] = ['nullable', 'string', 'max:128'];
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
        $policy = FulfillmentPolicy::whereKey($policyId)->lockForUpdate()->first();
        if (!$policy) {
            throw ValidationException::withMessages(['hooks.ip_fulfillment_policy_id' => '请选择有效的 IP 管理策略']);
        }

        $binding = PlanOption::firstOrNew(['plan_id' => $plan->id]);
        $countries = $hooks['ip_countries'] ?? $binding->countries ?? [];
        if ($policy->mode === FulfillmentPolicy::AUTOMATIC && collect($countries)->contains(fn ($country) => blank($country['city'] ?? null))) {
            throw ValidationException::withMessages(['hooks.ip_countries' => '请为每个选项填写供应商使用的城市名称']);
        }
        $binding->fill(['fulfillment_policy_id' => $policyId, 'countries' => array_values($countries)])->save();
    }
}
