<?php

namespace Plugin\IpExits\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Plugin\IpExits\Services\ProcurementService;

class ProcurementController extends Controller
{
    public function saveProvider(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|string|max:36',
            'kind' => ['nullable', 'string', 'max:32', Rule::in(array_keys(ProcurementService::PROVIDER_TYPES))],
            'name' => 'required|string|max:128',
            'user_id' => 'nullable|string|max:128',
            'token' => 'nullable|string|max:2000',
            'enabled' => 'boolean',
        ]);

        $id = $data['id'] ?? (string) Str::uuid();
        $existing = DB::table('ip_providers')->where('id', $id)->first();
        $token = $data['token'] ?? null;
        if (($token === null || $token === '') && $existing) {
            $token = $existing->token;
        }

        DB::table('ip_providers')->updateOrInsert(
            ['id' => $id],
            [
                'kind' => $data['kind'] ?? 'wanzihk',
                'name' => $data['name'],
                'user_id' => $data['user_id'] ?? null,
                'token' => $token,
                'enabled' => $data['enabled'] ?? true,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return $this->success(['id' => $id]);
    }

    public function purchase(string $requestId)
    {
        try {
            $jobId = app(ProcurementService::class)->begin($requestId);
        } catch (\RuntimeException $e) {
            return $this->fail([409, $e->getMessage()]);
        }

        return $this->success(['job_id' => $jobId]);
    }

    public function resolvePurchase(Request $request, string $requestId)
    {
        $data = $request->validate(['resource_id' => 'required|uuid']);
        try {
            app(ProcurementService::class)->resolve($requestId, $data['resource_id']);
        } catch (\RuntimeException $e) {
            return $this->fail([409, $e->getMessage()]);
        }

        return $this->success(DB::table('ip_requests')->where('id', $requestId)->first());
    }

    public function syncProvider(Request $request, string $providerId)
    {
        $data = $request->validate([
            'product' => 'nullable|string|in:native,broadcast',
        ]);

        try {
            $result = app(ProcurementService::class)->sync(
                $providerId,
                $data['product'] ?? 'native'
            );
        } catch (\Throwable $e) {
            return $this->fail([502, $e->getMessage()]);
        }

        return $this->success($result);
    }
}
