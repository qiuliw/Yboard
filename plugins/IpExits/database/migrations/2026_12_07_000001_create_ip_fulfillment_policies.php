<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ip_fulfillment_policies')) {
            Schema::create('ip_fulfillment_policies', function (Blueprint $table) {
                $table->id();
                $table->string('name', 128);
                $table->unsignedBigInteger('server_id')->nullable();
                $table->string('mode', 16)->default('inherit');
                $table->timestamps();
            });
        }

        if (!Schema::hasColumn('ip_plan_options', 'fulfillment_policy_id')) {
            Schema::table('ip_plan_options', function (Blueprint $table) {
                $table->unsignedBigInteger('fulfillment_policy_id')->nullable()->index();
            });
        }

        DB::transaction(function () {
            $options = DB::table('ip_plan_options')->where('link_exclusive', true)->whereNull('fulfillment_policy_id');
            foreach ((clone $options)->distinct()->pluck('ingress_template_id') as $legacyNode) {
                $node = ctype_digit((string) $legacyNode)
                    ? DB::table('v2_server')->select('id', 'name')->find($legacyNode)
                    : null;
                $policyId = DB::table('ip_fulfillment_policies')->insertGetId([
                    'name' => $node ? mb_substr('独享 IP · ' . $node->name, 0, 128) : '独享 IP · 待配置节点',
                    'server_id' => $node?->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                (clone $options)->where('ingress_template_id', $legacyNode)->update(['fulfillment_policy_id' => $policyId]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('ip_plan_options', function (Blueprint $table) {
            $table->dropIndex(['fulfillment_policy_id']);
            $table->dropColumn('fulfillment_policy_id');
        });
        Schema::dropIfExists('ip_fulfillment_policies');
    }
};
