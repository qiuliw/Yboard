<?php

use App\Models\Server;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RETIRED_TEMPLATE = 'yboard-retired-ingress-template';

    public function up(): void
    {
        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->json('ip_ingress')->nullable();
        });
        Schema::table('ip_fulfillment_policies', function (Blueprint $table) {
            $table->unsignedBigInteger('machine_id')->nullable();
        });

        DB::transaction(function () {
            $sourceIds = DB::table('ip_fulfillment_policies')->pluck('server_id')
                ->merge(DB::table('ip_exit_links')->pluck('shared_template_id'))->filter()->unique();
            $profiles = [];
            $machines = DB::table('v2_server_machine')->pluck('id')->flip();

            foreach (Server::whereKey($sourceIds->all())->orderBy('id')->get() as $source) {
                $machineId = $source->machine_id;
                if (!$machines->has($machineId) || !$source->host
                    || !preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/D', (string) $source->port, $range)) {
                    continue;
                }
                $start = (int) $range[1];
                $end = (int) ($range[2] ?? $range[1]);
                if ($start < 1 || $end < $start || $end > 65535 || $source->server_port < 1
                    || $source->server_port + $end - $start > 65535) {
                    continue;
                }
                $profile = $source->only(['type', 'host', 'port', 'server_port', 'protocol_settings', 'cert_config',
                    'rate', 'rate_time_enable', 'rate_time_ranges', 'route_ids', 'tags', 'custom_outbounds', 'custom_routes']);
                if (!isset($profiles[$machineId])) {
                    $profiles[$machineId] = $profile;
                    DB::table('v2_server_machine')->where('id', $machineId)->update([
                        'ip_ingress' => json_encode($profile, JSON_THROW_ON_ERROR),
                    ]);
                }
                if ($profiles[$machineId] !== $profile) {
                    continue;
                }

                DB::table('ip_fulfillment_policies')->where('server_id', $source->id)->update(['machine_id' => $machineId]);
                if (!$source->enabled && !$source->show && !$source->group_ids
                    && !Server::where('parent_id', $source->id)->exists()
                    && !DB::table('ip_exit_links')->where('node_id', $source->id)->exists()) {
                    DB::table('v2_server')->where('id', $source->id)->update([
                        'tags' => json_encode([...($source->tags ?? []), self::RETIRED_TEMPLATE], JSON_THROW_ON_ERROR),
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        foreach (Server::whereJsonContains('tags', self::RETIRED_TEMPLATE)->get(['id', 'tags']) as $source) {
            DB::table('v2_server')->where('id', $source->id)->update([
                'tags' => json_encode(array_values(array_diff($source->tags, [self::RETIRED_TEMPLATE])), JSON_THROW_ON_ERROR),
            ]);
        }
        Schema::table('ip_fulfillment_policies', function (Blueprint $table) {
            $table->dropColumn('machine_id');
        });
        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->dropColumn('ip_ingress');
        });
    }
};
