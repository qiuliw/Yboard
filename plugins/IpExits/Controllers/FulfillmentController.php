<?php

namespace Plugin\IpExits\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Plugin\IpExits\Services\FulfillmentService;
use Plugin\IpExits\Services\OperationHistory;

class FulfillmentController extends Controller
{
    public function retry(string $jobId)
    {
        $job = DB::transaction(function () use ($jobId) {
            $job = DB::table('ip_fulfillment_jobs')->where('id', $jobId)
                ->whereIn('status', ['failed', 'awaiting_resource', 'blocked'])
                ->whereExists(fn ($query) => $query->from('ip_requests as request')
                    ->whereColumn('request.order_id', 'ip_fulfillment_jobs.order_id')->whereNotNull('request.policy_id'))
                ->lockForUpdate()->first();
            if (!$job) {
                return null;
            }

            OperationHistory::preserveFulfillmentFailure($job);
            DB::table('ip_fulfillment_jobs')->where('id', $jobId)
                ->update(['status' => 'pending', 'last_error' => null, 'updated_at' => now()]);
            OperationHistory::fulfillment((int) $job->order_id, 'retried');

            return DB::table('ip_fulfillment_jobs')->where('id', $jobId)->first();
        }, 3);
        if (!$job) {
            return $this->fail([409, '任务当前不能重试']);
        }

        return $this->success($job);
    }

    public function provision(string $jobId)
    {
        $job = DB::table('ip_fulfillment_jobs')->where('id', $jobId)->first();
        abort_unless($job, 404);
        if ($job->status !== 'pending'
            || !DB::table('ip_requests')->where('order_id', $job->order_id)
                ->whereNotNull('policy_id')->whereNotNull('resource_id')->exists()) {
            return $this->fail([409, '请确认订单已绑定策略、完成采购且任务待履约']);
        }

        try {
            app(FulfillmentService::class)->fulfill($jobId);
        } catch (\Throwable $e) {
            OperationHistory::fulfillment((int) $job->order_id, 'failed', FulfillmentService::failureReason($e));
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
