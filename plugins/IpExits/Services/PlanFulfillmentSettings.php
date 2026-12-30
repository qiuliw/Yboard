<?php

namespace Plugin\IpExits\Services;

use App\Exceptions\ApiException;
use App\Models\Plan;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Plugin\IpExits\Models\FulfillmentPolicy;
use Plugin\IpExits\Models\PlanOption;

class PlanFulfillmentSettings
{
    public const COUNTRY_NAMES = [
        'AU' => '澳大利亚', 'CA' => '加拿大', 'DE' => '德国', 'FR' => '法国',
        'GB' => '英国', 'HK' => '香港', 'ID' => '印尼', 'JP' => '日本',
        'KR' => '韩国', 'MY' => '马来西亚', 'SG' => '新加坡', 'TW' => '台湾', 'US' => '美国',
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
                $plan->setAttribute('ip_countries', array_map(function ($country) use ($plan) {
                    $prices = [];
                    foreach (Plan::LEGACY_PERIOD_MAPPING as $legacy => $period) {
                        if ($period !== Plan::PERIOD_RESET_TRAFFIC && isset($plan->prices[$period], $country['prices'][$period])) {
                            $prices[$legacy] = $this->priceInCents($country['prices'][$period]);
                        }
                    }

                    return [
                        'code' => $country['code'],
                        'name' => $country['name'] ?? self::COUNTRY_NAMES[$country['code']] ?? $country['code'],
                    ] + ($prices ? ['prices' => $prices] : []);
                }, $countries));
            }
        }

        return $plans;
    }

    public function basePrice(int $price, Plan $plan, string $period, array $options): int
    {
        if ($period === Plan::PERIOD_RESET_TRAFFIC) {
            return $price;
        }

        $binding = PlanOption::whereKey($plan->id)->lockForUpdate()->first();
        $choice = self::countryChoice($binding, $options['ip_country'] ?? null);
        $override = $choice['prices'][$period] ?? null;

        return $override === null ? $price : $this->priceInCents($override);
    }

    public static function countryChoice(?PlanOption $binding, ?string $code): ?array
    {
        $countries = collect($binding?->countries ?? []);
        if ($code === null && $countries->isEmpty()) {
            return null;
        }

        $choice = $code === null && $countries->count() === 1
            ? $countries->first() : $countries->firstWhere('code', $code);
        if (!$choice) {
            throw new ApiException('请选择该套餐支持的国家或地区', 422);
        }

        return $choice;
    }

    public function rules(array $rules): array
    {
        $rules['hooks.ip_fulfillment_policy_id'] = [
            'sometimes', 'nullable', 'integer', Rule::exists(FulfillmentPolicy::class, 'id'),
        ];
        $rules['hooks.ip_countries'] = ['sometimes', 'array', 'max:50'];
        $rules['hooks.ip_countries.*'] = ['array:code,name,city,prices,fulfillment_policy_id'];
        $rules['hooks.ip_countries.*.fulfillment_policy_id'] = ['nullable', 'integer', 'min:1'];
        $rules['hooks.ip_countries.*.code'] = ['required', 'string', 'regex:/^[A-Z]{2}$/D', 'distinct'];
        $rules['hooks.ip_countries.*.name'] = ['nullable', 'string', 'max:64'];
        $rules['hooks.ip_countries.*.city'] = ['nullable', 'string', 'max:128'];
        $periods = array_diff(array_keys(Plan::getAvailablePeriods()), [Plan::PERIOD_RESET_TRAFFIC]);
        $rules['hooks.ip_countries.*.prices'] = ['sometimes', 'array:' . implode(',', $periods)];
        $rules['hooks.ip_countries.*.prices.*'] = ['nullable', 'numeric', 'min:0.01', 'max:21474836.47', 'regex:/^\d+(?:\.\d{1,2})?$/D'];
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
        $binding = PlanOption::firstOrNew(['plan_id' => $plan->id]);
        $countries = $hooks['ip_countries'] ?? $binding->countries ?? [];
        $ids = array_filter([$policyId, ...array_column($countries, 'fulfillment_policy_id')]);
        $policies = FulfillmentPolicy::whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if (!$policies->has($policyId)) {
            throw ValidationException::withMessages(['hooks.ip_fulfillment_policy_id' => '请选择有效的 IP 管理策略']);
        }

        foreach ($countries as $index => $country) {
            $policy = $policies->get($country['fulfillment_policy_id'] ?? $policyId);
            if (!$policy) {
                throw ValidationException::withMessages(["hooks.ip_countries.$index.fulfillment_policy_id" => "请为 {$country['code']} 选择有效的 IP 管理策略"]);
            }
            if (isset($country['fulfillment_policy_id'])) {
                $countries[$index]['fulfillment_policy_id'] = $policy->id;
            } else {
                unset($countries[$index]['fulfillment_policy_id']);
            }
            if ($policy->source === FulfillmentPolicy::RANDOM_INVENTORY) {
                unset($countries[$index]['city']);
            } elseif ($policy->mode === FulfillmentPolicy::AUTOMATIC && blank($country['city'] ?? null)) {
                throw ValidationException::withMessages(["hooks.ip_countries.$index.city" => "请为 {$country['code']} 填写供应商使用的城市名称"]);
            }
        }
        $binding->fill(['fulfillment_policy_id' => $policyId, 'countries' => array_values($countries)])->save();
    }

    private function priceInCents(int|float|string $price): int
    {
        return (int) round((float) $price * 100);
    }
}
