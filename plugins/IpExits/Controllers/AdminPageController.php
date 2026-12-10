<?php

namespace Plugin\IpExits\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Plugin\IpExits\Models\FulfillmentPolicy;
use Plugin\IpExits\Services\ProcurementService;

class AdminPageController extends Controller
{
    public function data()
    {
        $nodes = Server::whereNotIn('id', DB::table('ip_exit_links')->select('node_id'))
            ->orderBy('sort')->orderBy('name')->get(['id', 'name']);
        $policies = FulfillmentPolicy::select(['id', 'name', 'server_id', 'mode', 'provider_id', 'country', 'city', 'days', 'product', 'business'])
            ->with('server:id,name')->withCount('planOptions')->orderBy('name')->get();
        $providers = DB::table('ip_providers')->orderBy('name')->get(['id', 'name', 'kind', 'user_id', 'enabled']);
        $providerTypes = ProcurementService::PROVIDER_TYPES;
        $requests = DB::table('ip_requests')->orderByDesc('created_at')->limit(50)
            ->get(['id', 'trade_no', 'user_id', 'policy_id', 'provider_id', 'country', 'city', 'days', 'product', 'business', 'status', 'resource_id']);
        $inventory = DB::table('ip_resources')
            ->where('status', 'available')->whereNull('user_id')->whereNull('purchase_request_id')
            ->orderByDesc('updated_at')->limit(100)
            ->get(['id', 'provider_id', 'public_ip', 'external_id', 'country', 'city']);
        $jobs = DB::table('ip_fulfillment_jobs as job')
            ->leftJoin('ip_requests as request', 'request.order_id', '=', 'job.order_id')
            ->leftJoin('v2_plan as plan', 'plan.id', '=', 'job.plan_id')
            ->leftJoin('v2_order as panel_order', 'panel_order.id', '=', 'job.order_id')
            ->orderByDesc('job.created_at')->limit(100)
            ->get(['job.id', 'job.order_id', 'panel_order.trade_no', 'job.status', 'job.last_error',
                'plan.name as plan_name', 'request.resource_id', 'request.policy_id']);
        $purchaseJobs = DB::table('ip_jobs')->whereIn('request_id', $requests->pluck('id'))
            ->orderByDesc('created_at')->get(['request_id', 'status', 'provider_id', 'operation'])->unique('request_id')->keyBy('request_id');
        foreach ($purchaseJobs as $purchase) {
            $operation = json_decode($purchase->operation ?? '{}', true);
            $purchase->channel_metadata = $operation['channel_metadata'] ?? null;
            unset($purchase->operation);
        }
        $policyById = $policies->keyBy('id');
        $providerById = $providers->keyBy('id');
        foreach ($requests as $request) {
            $request->purchase = $purchaseJobs->get($request->id);
            $policy = $policyById->get($request->policy_id);
            $settings = ProcurementService::settingsFor($request, $policy);
            $provider = $providerById->get($request->purchase?->provider_id ?? $settings['provider_id']);
            $request->policy_name = $policy?->name;
            $request->provider_name = $provider?->name;
            $request->purchase_city = $settings['city'];
            $request->purchase_country = $settings['country'];
            $request->purchase_days = $settings['days'];
            $request->can_purchase = $policy && !$request->purchase && !$request->resource_id
                && in_array($request->status, ['paid', 'fulfilling'], true)
                && $provider?->enabled && isset($providerTypes[$provider->kind])
                && $settings['city'] && $settings['days'] && $settings['product'] && $settings['business'];
        }

        return $this->success(compact(
            'nodes', 'policies', 'providers', 'providerTypes', 'requests', 'inventory', 'jobs'
        ))->header('Cache-Control', 'private, no-store');
    }
}
