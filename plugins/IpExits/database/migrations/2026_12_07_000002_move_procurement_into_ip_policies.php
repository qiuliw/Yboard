<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('ip_fulfillment_policies', 'provider_id')) {
            Schema::table('ip_fulfillment_policies', function (Blueprint $table) {
                $table->string('provider_id', 36)->nullable();
                $table->string('country', 8)->nullable();
                $table->string('city', 128)->nullable();
                $table->unsignedInteger('days')->nullable();
                $table->string('product', 16)->default('native');
                $table->string('business', 128)->default('other');
            });
        }

        if (!Schema::hasColumn('ip_requests', 'policy_id')) {
            Schema::table('ip_requests', function (Blueprint $table) {
                $table->unsignedBigInteger('policy_id')->nullable()->index();
                $table->string('provider_id', 36)->nullable();
                $table->string('product', 16)->nullable();
                $table->string('business', 128)->nullable();
            });
        }

        DB::transaction(function () {
            $config = json_decode(DB::table('v2_plugins')->where('code', 'ip_exits')->value('config') ?? '{}', true);
            $defaults = [
                'provider_id' => DB::table('ip_providers')->where('id', $config['provider_id'] ?? null)->value('id'),
                'product' => in_array($config['product'] ?? null, ['native', 'broadcast'], true) ? $config['product'] : 'native',
                'business' => mb_substr(trim((string) ($config['business'] ?? '')) ?: 'other', 0, 128),
            ];

            foreach (DB::table('ip_fulfillment_policies')->orderBy('id')->get() as $policy) {
                $this->movePlanOffers($policy, $defaults);
            }

            DB::table('ip_requests as request')
                ->join('ip_fulfillment_jobs as job', 'job.order_id', '=', 'request.order_id')
                ->join('ip_plan_options as option', 'option.plan_id', '=', 'job.plan_id')
                ->join('ip_fulfillment_policies as policy', 'policy.id', '=', 'option.fulfillment_policy_id')
                ->whereNull('request.policy_id')
                ->whereIn('request.status', ['awaiting_payment', 'pending', 'paid', 'fulfilling'])
                ->whereNotExists(fn ($query) => $query->from('ip_jobs')->whereColumn('request_id', 'request.id'))
                ->select('request.id', 'policy.id as policy_id', 'policy.provider_id', 'policy.product', 'policy.business')
                ->chunkById(200, function ($requests) {
                    foreach ($requests as $request) {
                        DB::table('ip_requests')->where('id', $request->id)->update([
                            'policy_id' => $request->policy_id,
                            'provider_id' => $request->provider_id,
                            'product' => $request->product,
                            'business' => $request->business,
                        ]);
                    }
                }, 'request.id', 'id');

            DB::table('ip_requests')->whereNull('policy_id')->whereNull('provider_id')
                ->whereIn('status', ['awaiting_payment', 'pending', 'paid', 'fulfilling'])
                ->whereNotExists(fn ($query) => $query->from('ip_jobs')->whereColumn('request_id', 'ip_requests.id'))
                ->update($defaults);
        });
    }

    private function movePlanOffers(object $policy, array $defaults): void
    {
        $plans = DB::table('ip_plan_options as option')->leftJoin('ip_offers as offer', function ($join) {
            $join->on('offer.id', '=', 'option.exclusive_offer_id')
                ->on('offer.plan_id', '=', 'option.plan_id')->where('offer.active', true);
        })->where('option.fulfillment_policy_id', $policy->id)->orderBy('option.plan_id')
            ->get(['option.plan_id', 'offer.country', 'offer.city', 'offer.days', 'offer.duration_days']);
        $groups = $plans->groupBy(fn ($plan) => json_encode([
            $plan->country, $plan->city, $plan->days ?: $plan->duration_days,
        ], JSON_THROW_ON_ERROR));
        foreach ($groups->values() as $index => $group) {
            $offer = $group->first();
            $purchase = $defaults + [
                'country' => $offer->country, 'city' => $offer->city, 'days' => $offer->days ?: $offer->duration_days,
            ];
            if ($index === 0) {
                DB::table('ip_fulfillment_policies')->where('id', $policy->id)->update($purchase);
                continue;
            }

            $city = mb_substr((string) $offer->city, 0, 48);
            $suffix = $city ? " · {$city} · {$purchase['days']}天" : ' · 待配置采购';
            $id = DB::table('ip_fulfillment_policies')->insertGetId($purchase + [
                'name' => mb_substr($policy->name, 0, max(0, 128 - mb_strlen($suffix))) . $suffix,
                'server_id' => $policy->server_id,
                'mode' => $policy->mode,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('ip_plan_options')->whereIn('plan_id', $group->pluck('plan_id'))->update(['fulfillment_policy_id' => $id]);
        }
    }

    public function down(): void
    {
        // Keep the migrated policies and paid-order purchase snapshots.
    }
};
