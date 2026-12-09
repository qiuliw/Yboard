<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $hasLegacyBinding = Schema::hasColumn('ip_plan_options', 'link_exclusive');
        DB::transaction(function () use ($hasLegacyBinding) {
            $plugin = DB::table('v2_plugins')->where('code', 'ip_exits');
            $config = json_decode($plugin->value('config') ?? '{}', true) ?: [];
            $mode = filter_var($config['auto_fulfill'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'automatic' : 'manual';
            if ($hasLegacyBinding) {
                $this->migrateLateLegacyBindings($config, $mode);
                DB::table('ip_plan_options')->where('link_exclusive', false)->delete();
            }
            DB::table('ip_plan_options')->whereNull('fulfillment_policy_id')->delete();
            DB::table('ip_fulfillment_policies')->where('mode', 'inherit')->update(['mode' => $mode]);
            $this->linkOpenRequests();
            unset($config['auto_fulfill'], $config['provider_id'], $config['product'], $config['business'], $config['port_start'], $config['port_end']);
            $plugin->update(['config' => json_encode((object) $config, JSON_THROW_ON_ERROR)]);
        });

        if ($hasLegacyBinding) {
            Schema::table('ip_plan_options', function (Blueprint $table) {
                $table->dropColumn(['link_exclusive', 'exclusive_offer_id', 'ingress_template_id']);
                $table->unsignedBigInteger('fulfillment_policy_id')->nullable(false)->change();
            });
        }
        Schema::table('ip_fulfillment_policies', function (Blueprint $table) {
            $table->string('mode', 16)->default('manual')->change();
        });
    }

    private function migrateLateLegacyBindings(array $config, string $mode): void
    {
        $provider = DB::table('ip_providers')->where('id', $config['provider_id'] ?? null)->value('id');
        $product = in_array($config['product'] ?? null, ['native', 'broadcast'], true) ? $config['product'] : 'native';
        $business = mb_substr(trim((string) ($config['business'] ?? '')) ?: 'other', 0, 128);
        DB::table('ip_plan_options as option')
            ->leftJoin('ip_offers as offer', function ($join) {
                $join->on('offer.id', '=', 'option.exclusive_offer_id')
                    ->on('offer.plan_id', '=', 'option.plan_id')->where('offer.active', true);
            })
            ->leftJoin('v2_plan as plan', 'plan.id', '=', 'option.plan_id')
            ->where('option.link_exclusive', true)->whereNull('option.fulfillment_policy_id')
            ->select('option.plan_id', 'option.ingress_template_id', 'plan.name', 'offer.country', 'offer.city', 'offer.days', 'offer.duration_days')
            ->chunkById(200, function ($bindings) use ($provider, $product, $business, $mode) {
                foreach ($bindings as $binding) {
                    $node = ctype_digit((string) $binding->ingress_template_id)
                        ? DB::table('v2_server')->where('id', (int) $binding->ingress_template_id)->value('id')
                        : null;
                    $policy = DB::table('ip_fulfillment_policies')->insertGetId([
                        'name' => mb_substr('独享 IP · ' . ($binding->name ?? "#{$binding->plan_id}"), 0, 128),
                        'server_id' => $node,
                        'mode' => $mode,
                        'provider_id' => $provider,
                        'country' => $binding->country,
                        'city' => $binding->city,
                        'days' => $binding->days ?: $binding->duration_days,
                        'product' => $product,
                        'business' => $business,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    DB::table('ip_plan_options')->where('plan_id', $binding->plan_id)->update(['fulfillment_policy_id' => $policy]);
                }
            }, 'option.plan_id', 'plan_id');
    }

    private function linkOpenRequests(): void
    {
        DB::table('ip_requests as request')
            ->join('ip_fulfillment_jobs as job', 'job.order_id', '=', 'request.order_id')
            ->join('ip_plan_options as option', 'option.plan_id', '=', 'job.plan_id')
            ->whereNull('request.policy_id')
            ->whereIn('request.status', ['awaiting_payment', 'pending', 'paid', 'fulfilling'])
            ->select('request.id', 'option.fulfillment_policy_id')
            ->chunkById(200, function ($requests) {
                foreach ($requests as $request) {
                    DB::table('ip_requests')->where('id', $request->id)->update(['policy_id' => $request->fulfillment_policy_id]);
                }
            }, 'request.id', 'id');
    }

    public function down(): void
    {
        // Keep the migrated bindings, procurement history, and order snapshots.
    }
};
