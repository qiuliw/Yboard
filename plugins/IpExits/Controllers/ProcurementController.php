<?php

namespace Plugin\IpExits\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Plugin\IpExits\Services\FulfillmentService;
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

    public function purchase(Request $request, string $requestId)
    {
        $data = $request->validate(['retry_attempt_id' => 'nullable|uuid']);
        try {
            $jobId = app(ProcurementService::class)->begin($requestId, $data['retry_attempt_id'] ?? null);
        } catch (\RuntimeException $e) {
            return $this->fail([409, $e->getMessage()]);
        }

        return $jobId
            ? $this->success(['job_id' => $jobId])
            : $this->fail([409, '该订单正在采购，请等待供应商返回结果']);
    }

    public function purchaseInventory(Request $request)
    {
        $purchase = $request->validate([
            'purchase_id' => 'required|uuid',
            'provider_id' => 'required|string|max:36',
            'product' => 'required|in:native,broadcast',
            'business' => 'required|string|max:128',
            'country' => 'nullable|string|regex:/^[A-Z]{2}$/D',
            'city' => 'required|string|max:128',
            'days' => 'required|integer|min:1|max:366',
        ]);
        $jobId = $purchase['purchase_id'];
        unset($purchase['purchase_id']);
        try {
            app(ProcurementService::class)->buyForInventory($jobId, $purchase + ['country' => null]);
        } catch (\RuntimeException $e) {
            return $this->fail([409, $e->getMessage()]);
        }

        return $this->success(['job_id' => $jobId]);
    }

    public function shareInventory(Request $request, string $resourceId)
    {
        $data = $request->validate([
            'machine_id' => 'required|integer|min:1',
            'group_id' => 'required_without:group_ids|integer|min:1',
            'group_ids' => 'required_without:group_id|array|min:1|max:50',
            'group_ids.*' => 'required|integer|min:1|distinct',
        ]);
        try {
            $nodeId = app(FulfillmentService::class)->shareInventory($resourceId, $data['machine_id'], $data['group_ids'] ?? $data['group_id']);
        } catch (\RuntimeException $e) {
            return $this->fail([409, $e->getMessage()]);
        }

        return $this->success(['node_id' => $nodeId]);
    }

    public function assignInventoryToUser(Request $request, string $resourceId)
    {
        $data = $request->validate([
            'email' => 'required|email|max:254',
            'machine_id' => 'required|integer|min:1',
        ]);
        $userId = User::where('email', User::normalizeEmail($data['email']))->value('id');
        if (!$userId) {
            return $this->fail([404, '未找到该用户']);
        }

        try {
            $nodeId = app(FulfillmentService::class)->assignInventoryToUser($resourceId, $userId, $data['machine_id']);
        } catch (\RuntimeException $e) {
            return $this->fail([409, $e->getMessage()]);
        }

        return $this->success(['node_id' => $nodeId]);
    }

    public function updateSharedInventory(Request $request, string $resourceId)
    {
        $data = $request->validate([
            'node_id' => 'required|integer|min:1',
            'revision' => 'required|integer|min:0',
            'machine_id' => 'nullable|integer|min:1',
            'group_ids' => 'required|array|min:1|max:50',
            'group_ids.*' => 'required|integer|min:1|distinct',
        ]);
        try {
            $nodeId = app(FulfillmentService::class)->updateSharedInventory($resourceId, $data['node_id'],
                $data['revision'], $data['machine_id'] ?? null, $data['group_ids']);
        } catch (\RuntimeException $e) {
            return $this->fail([409, $e->getMessage()]);
        }

        return $this->success(['node_id' => $nodeId]);
    }

    public function removeSharedInventory(Request $request, string $resourceId)
    {
        $data = $request->validate([
            'node_id' => 'required|integer|min:1',
            'revision' => 'required|integer|min:0',
        ]);
        try {
            app(FulfillmentService::class)->removeSharedInventory($resourceId, $data['node_id'], $data['revision']);
        } catch (\RuntimeException $e) {
            return $this->fail([409, $e->getMessage()]);
        }

        return $this->success(true);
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
