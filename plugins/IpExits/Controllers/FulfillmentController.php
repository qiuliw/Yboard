<?php

namespace Plugin\IpExits\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Plugin\IpExits\Models\FulfillmentPolicy;
use Plugin\IpExits\Services\FulfillmentService;
use Plugin\IpExits\Services\ProcurementService;

class FulfillmentController extends Controller
{
    public function retry(string $jobId)
    {
        return DB::transaction(function () use ($jobId) {
            $job = DB::table('ip_fulfillment_jobs')->where('id', $jobId)
                ->whereIn('status', ['failed', 'awaiting_resource', 'blocked'])
                ->whereExists(fn ($query) => $query->from('ip_requests as request')
                    ->whereColumn('request.order_id', 'ip_fulfillment_jobs.order_id')->whereNotNull('request.policy_id'))
                ->lockForUpdate()->first();
            if (!$job) {
                return $this->fail([409, '任务当前不能重试']);
            }

            $meta = json_decode($job->meta ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $meta['attempts'][] = [
                'status' => $job->status, 'error' => $job->last_error, 'ended_at' => $job->updated_at,
                'retried_at' => now()->toDateTimeString(), 'operator_id' => request()->user()?->id,
            ];
            $requestId = DB::table('ip_requests')->where('order_id', $job->order_id)->value('id');
            $procurement = app(ProcurementService::class);
            $attempt = $requestId ? $procurement->latestAttempt($requestId) : null;
            if ($attempt && $procurement->canRetry($attempt)) {
                $meta['purchase_retry_id'] = $attempt->id;
            }
            DB::table('ip_fulfillment_jobs')->where('id', $jobId)->update([
                'status' => 'pending', 'last_error' => null, 'updated_at' => now(),
                'meta' => json_encode($meta, JSON_THROW_ON_ERROR),
            ]);

            return $this->success(DB::table('ip_fulfillment_jobs')->where('id', $jobId)->first());
        }, 3);
    }

    public function provision(string $jobId)
    {
        $job = DB::table('ip_fulfillment_jobs')->where('id', $jobId)->first();
        abort_unless($job, 404);
        if ($job->status !== 'pending'
            || !DB::table('ip_requests as request')
                ->join('ip_fulfillment_policies as policy', 'policy.id', '=', 'request.policy_id')
                ->where('request.order_id', $job->order_id)
                ->where(fn ($query) => $query->whereNotNull('request.resource_id')
                    ->orWhereNotNull('request.renewal_resource_id')
                    ->orWhere('request.source', FulfillmentPolicy::RANDOM_INVENTORY)
                    ->orWhere(fn ($legacy) => $legacy->whereNull('request.source')
                        ->where('policy.source', FulfillmentPolicy::RANDOM_INVENTORY)))->exists()) {
            return $this->fail([409, '请确认订单已绑定策略，且任务处于待履约状态']);
        }

        try {
            app(FulfillmentService::class)->fulfill($jobId);
        } catch (\Throwable $e) {
            Log::warning('Manual dedicated IP fulfillment did not complete', [
                'job_id' => $jobId,
                'error_type' => $e::class,
            ]);
            return $this->fail([409, '开通未完成，请核对采购记录与履约策略']);
        }

        $job = DB::table('ip_fulfillment_jobs')->where('id', $jobId)->first();
        if ($job->status !== 'completed') {
            return $this->fail([409, $job->last_error ?? '履约尚未完成，请刷新后核对任务状态']);
        }

        return $this->success($job);
    }
}
