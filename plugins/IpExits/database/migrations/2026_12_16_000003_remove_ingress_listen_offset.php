<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->updateProfiles(function (array $profile): array {
            unset($profile['server_port']);

            return $profile;
        });
    }

    public function down(): void
    {
        $this->updateProfiles(fn (array $profile) => $profile + ['server_port' => (int) explode('-', $profile['port'], 2)[0]]);
    }

    private function updateProfiles(callable $update): void
    {
        DB::transaction(function () use ($update) {
            $machines = DB::table('v2_server_machine')->whereNotNull('ip_ingress')->lockForUpdate()->get(['id', 'ip_ingress']);
            foreach ($machines as $machine) {
                $profile = json_decode($machine->ip_ingress, true, flags: JSON_THROW_ON_ERROR);
                $updated = $update($profile);
                if ($profile !== $updated) {
                    DB::table('v2_server_machine')->where('id', $machine->id)
                        ->update(['ip_ingress' => json_encode($updated, JSON_THROW_ON_ERROR)]);
                }
            }
        });
    }
};
