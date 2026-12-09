<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $plugins = DB::table('v2_plugins')->whereIn('code', ['ip_exits', 'ip_commerce'])->get()->keyBy('code');
        if ($plugins->isEmpty()) {
            return;
        }

        // Keep the original migration filenames so either legacy installation can reuse its schema.
        app('migrator')->run(array_filter(
            glob(base_path('plugins/IpExits/database/migrations/*.php')),
            fn (string $file) => basename($file) <= '2026_03_20_000003_scope_reserved_ports_to_normal_node_templates.php'
        ));

        DB::transaction(function () use ($plugins) {
            $plugin = $plugins->get('ip_exits') ?? $plugins->get('ip_commerce');
            $record = [
                'code' => 'ip_exits',
                'name' => '独享 IP',
                'version' => '0.4.0',
                'updated_at' => now(),
            ];
            if (version_compare($plugin->version, '0.4.0', '<') && empty($plugins->get('ip_commerce')?->is_enabled)) {
                $config = json_decode($plugin->config ?? '{}', true);
                if (!empty($config['auto_fulfill'])) {
                    $config['auto_fulfill'] = false;
                    $record['config'] = json_encode($config, JSON_THROW_ON_ERROR);
                }
            }

            DB::table('v2_plugins')->where('id', $plugin->id)->update($record);
            DB::table('v2_plugins')->where('code', 'ip_commerce')->delete();
        });
    }

    public function down(): void
    {
        // Preserve the unified installation and its business data on rollback.
    }
};
