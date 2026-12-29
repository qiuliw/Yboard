<?php

namespace Plugin\IpExits\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ServerMachine;
use Illuminate\Support\Facades\DB;
use Plugin\IpExits\Models\FulfillmentPolicy;
use Plugin\IpExits\Models\PlanOption;
use Plugin\IpExits\Services\EgressMachines;
use Plugin\IpExits\Services\FulfillmentService;
use Plugin\IpExits\Services\ProcurementService;
use Plugin\IpExits\Services\WanzihkRequestException;

class AdminPageController extends Controller
{
    public function data()
    {
        $machines = ServerMachine::orderBy('name')->get(['id', 'name', 'is_active', 'ip_ingress'])
            ->map(fn (ServerMachine $machine) => $machine->only(['id', 'name', 'is_active']) + [
                'ingress' => $machine->ip_ingress ? array_intersect_key($machine->ip_ingress,
                    array_flip(['host', 'port'])) : null,
            ]);
        $sharedGroups = app(FulfillmentService::class)->sharedGroupQuery()->orderBy('name')->get(['id', 'name']);
        $policies = FulfillmentPolicy::select(['id', 'name', 'machine_id', 'mode', 'source', 'egress_machine_id', 'provider_id', 'country', 'city', 'days', 'product', 'business'])
            ->with('machine:id,name')->orderBy('name')->get();
        $planCounts = PlanOption::policyPlanCounts();
        foreach ($policies as $policy) {
            $policy->plan_options_count = $planCounts[$policy->id] ?? 0;
        }
        $providers = DB::table('ip_providers')->orderBy('name')->get(['id', 'name', 'kind', 'user_id', 'enabled']);
        $providerTypes = ProcurementService::PROVIDER_TYPES;
        $requests = DB::table('ip_requests')->orderByDesc('created_at')->limit(50)
            ->get(['id', 'trade_no', 'user_id', 'policy_id', 'source', 'egress_machine_id', 'fulfillment_mode', 'required_until', 'renewal_resource_id', 'provider_id', 'country', 'city', 'days', 'product', 'business', 'status', 'resource_id', 'created_at']);
        $inventory = DB::table('ip_resources as resource')
            ->leftJoin('ip_exit_links as link', 'link.resource_id', '=', 'resource.id')
            ->leftJoin('v2_server as node', 'node.id', '=', 'link.node_id')
            ->leftJoin((new ServerMachine())->getTable() . ' as machine', 'machine.id', '=', 'node.machine_id')
            ->leftJoin('ip_requests as request', 'request.id', '=', 'resource.purchase_request_id')
            ->leftJoin('v2_user as owner', 'owner.id', '=', DB::raw('COALESCE(resource.user_id, request.user_id)'))
            ->where(fn ($query) => $query->whereIn('resource.status', ['shared', 'bound', 'reserved'])
                ->orWhereNotNull('resource.egress_machine_id')
                ->orWhere(fn ($expired) => $expired->where('resource.status', 'expired')->whereNotNull('resource.user_id'))
                ->orWhere(fn ($available) => $available->where('resource.status', 'available')
                    ->whereNull('resource.user_id')->whereNull('resource.purchase_request_id')))
            ->orderByDesc('resource.updated_at')
            ->get(['resource.id', 'resource.provider_id', 'resource.egress_machine_id', 'resource.public_ip', 'resource.external_id',
                'resource.country', 'resource.city', 'resource.status', 'resource.expires_at', 'node.name as node_name',
                'node.port as node_port', 'node.group_ids as node_groups', 'node.tags as node_tags',
                'machine.name as machine_name', 'link.node_id', 'link.revision', 'link.expires_at as access_expires_at',
                'owner.email as owner_email', 'request.trade_no', DB::raw('COALESCE(resource.user_id, request.user_id) as owner_id')])
            ->map(function ($resource) {
                if ($resource->status === 'available' && $resource->expires_at && $resource->expires_at <= now()->toDateTimeString()) {
                    $resource->status = 'expired';
                }
                $resource->group_ids = json_decode($resource->node_groups ?? '[]', true);
                $resource->can_manage_share = $resource->status === 'shared' && (!$resource->node_name
                    || in_array('yboard-shared', json_decode($resource->node_tags ?? '[]', true) ?? [], true));
                unset($resource->node_tags, $resource->node_groups);

                return $resource;
            });
        $jobs = DB::table('ip_fulfillment_jobs as job')
            ->leftJoin('ip_requests as request', 'request.order_id', '=', 'job.order_id')
            ->leftJoin('v2_plan as plan', 'plan.id', '=', 'job.plan_id')
            ->leftJoin('ip_resources as selected', 'selected.id', '=', 'request.resource_id')
            ->leftJoin('v2_order as panel_order', 'panel_order.id', '=', 'job.order_id')
            ->orderByDesc('job.created_at')->limit(100)
            ->get(['job.id', 'job.order_id', 'panel_order.trade_no', 'job.status', 'job.last_error', 'job.meta', 'job.updated_at',
                'plan.name as plan_name', 'request.resource_id', 'request.policy_id', 'request.source', 'request.renewal_resource_id', 'request.id as request_id',
                'selected.public_ip as allocated_ip']);
        $requestIds = $requests->pluck('id')->merge($jobs->pluck('request_id')->filter())->unique();
        $procurement = app(ProcurementService::class);
        $purchaseJobs = DB::table('ip_jobs')->whereIn('request_id', $requestIds)
            ->orderByDesc('attempt')->latest('created_at')->orderByDesc('id')
            ->get(['id', 'request_id', 'status', 'provider_id', 'operation', 'result', 'created_at', 'attempt'])
            ->groupBy('request_id')->map(function ($attempts) use ($procurement) {
                $latest = $attempts->first();
                $latest->retryable = $procurement->canRetry($latest);
                $operation = json_decode($latest->operation ?? '{}', true);
                $latest->channel_metadata = $operation['channel_metadata'] ?? null;
                $latest->failure = $this->purchaseFailure($latest);
                $latest->status = $this->purchaseStatus($latest->status, $latest->failure);
                $latest->previous_attempts = $attempts->slice(1)->map(function ($attempt) {
                    $failure = $this->purchaseFailure($attempt);
                    return ['attempt' => $attempt->attempt, 'status' => $this->purchaseStatus($attempt->status, $failure),
                        'failure' => $failure, 'created_at' => $attempt->created_at];
                })->values();
                unset($latest->operation, $latest->result);

                return $latest;
            });
        $policyById = $policies->keyBy('id');
        foreach ($jobs as $job) {
            $job->purchase_failure = $purchaseJobs->get($job->request_id)?->failure;
            $job->source ??= $policyById->get($job->policy_id)?->source;
            $job->attempts = json_decode($job->meta ?? '{}', true)['attempts'] ?? [];
            unset($job->meta);
        }
        $providerById = $providers->keyBy('id');
        foreach ($requests as $request) {
            $request->purchase = $purchaseJobs->get($request->id);
            $policy = $policyById->get($request->policy_id);
            $settings = ProcurementService::settingsFor($request, $policy);
            $provider = $providerById->get($request->purchase?->provider_id ?? $settings['provider_id']);
            $request->policy_name = $policy?->name;
            $request->source ??= $policy?->source;
            $request->provider_name = $provider?->name;
            $request->purchase_city = $settings['city'];
            $request->purchase_country = $settings['country'];
            $request->purchase_days = $settings['days'];
            $request->can_purchase = ($policy || $request->fulfillment_mode)
                && $request->source !== FulfillmentPolicy::RANDOM_INVENTORY
                && (!$request->purchase || $request->purchase->retryable) && !$request->resource_id && !$request->renewal_resource_id
                && in_array($request->status, ['paid', 'fulfilling'], true)
                && $provider?->enabled && isset($providerTypes[$provider->kind])
                && $settings['city'] && $settings['days'] && $settings['product'] && $settings['business'];
        }

        $inventoryPurchases = DB::table('ip_jobs')->whereNull('request_id')->orderByDesc('created_at')->limit(50)
            ->get(['id', 'provider_id', 'status', 'operation', 'result', 'created_at'])
            ->map(function ($job) use ($providerById) {
                $operation = json_decode($job->operation ?? '{}', true);
                $failure = $this->purchaseFailure($job);
                $status = $this->purchaseStatus($job->status, $failure);
                return [
                    'id' => $job->id, 'inventory_purchase' => true,
                    'provider_name' => $providerById->get($job->provider_id)?->name,
                    'purchase_country' => $operation['purchase']['country'] ?? null,
                    'purchase_city' => $operation['purchase']['city'] ?? null,
                    'status' => $status, 'created_at' => $job->created_at,
                    'purchase' => [
                        'status' => $status,
                        'channel_metadata' => $operation['channel_metadata'] ?? null,
                        'failure' => $failure,
                    ],
                ];
            });
        $requests = $requests->concat($inventoryPurchases)->sortByDesc('created_at')->take(50)->values();

        $egressMachines = app(EgressMachines::class)->machines();
        return $this->success(compact(
            'machines', 'egressMachines', 'sharedGroups', 'policies', 'providers', 'providerTypes', 'requests', 'inventory', 'jobs'
        ))->header('Cache-Control', 'private, no-store');
    }

    private function purchaseFailure(object $purchase): ?array
    {
        if (!in_array($purchase->status, ['unknown', 'failed'], true)) {
            return null;
        }

        $result = json_decode($purchase->result ?? '{}', true);
        if (!is_string($result['message'] ?? null)) {
            return null;
        }

        return array_intersect_key($result, array_flip(['message', 'vendor_code', 'http_status']));
    }

    private function purchaseStatus(string $status, ?array $failure): string
    {
        if ($status === 'unknown' && (int) ($failure['vendor_code'] ?? 0) === WanzihkRequestException::INSUFFICIENT_CREDIT) {
            return 'failed';
        }

        return $status;
    }
}
