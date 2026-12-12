<?php

namespace Plugin\IpExits\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OperationHistory
{
    public static function purchase(string $jobId, string $status, array $details = [], ?string $time = null): void
    {
        DB::table('ip_operation_history')->insert([
            'purchase_job_id' => $jobId,
            'stage' => 'purchase',
            'status' => $status,
            'message' => $details['message'] ?? null,
            'vendor_code' => $details['vendor_code'] ?? null,
            'http_status' => $details['http_status'] ?? null,
            'created_at' => $time ?? now(),
        ]);
    }

    public static function fulfillment(int $orderId, string $status, ?string $message = null, ?string $time = null): void
    {
        DB::table('ip_operation_history')->insert([
            'order_id' => $orderId,
            'stage' => 'fulfillment',
            'status' => $status,
            'message' => $message,
            'created_at' => $time ?? now(),
        ]);
    }

    public static function preservePurchaseFailure(object $job): void
    {
        if (!in_array($job->status, ['failed', 'unknown'], true)
            || DB::table('ip_operation_history')->where('purchase_job_id', $job->id)->where('status', 'failed')->exists()) {
            return;
        }

        $details = json_decode($job->result ?? '{}', true);
        if (is_string($details['message'] ?? null)) {
            self::purchase($job->id, 'failed', $details, $job->updated_at);
        }
    }

    public static function preserveFulfillmentFailure(object $job): void
    {
        if (!$job->last_error || DB::table('ip_operation_history')->where('order_id', $job->order_id)
            ->where('stage', 'fulfillment')->where('status', $job->status)
            ->where('message', $job->last_error)->where('created_at', $job->updated_at)->exists()) {
            return;
        }

        self::fulfillment((int) $job->order_id, $job->status, $job->last_error, $job->updated_at);
    }

    public static function forOrder(int $orderId): Collection
    {
        $order = DB::table('v2_order')->where('id', $orderId)->first(['paid_at']);
        abort_unless($order, 404);

        $jobs = DB::table('ip_jobs')->join('ip_requests', 'ip_jobs.request_id', '=', 'ip_requests.id')
            ->where('ip_requests.order_id', $orderId)->select('ip_jobs.id');
        $events = self::timeline(DB::table('ip_operation_history')->where('order_id', $orderId)
            ->orWhereIn('purchase_job_id', $jobs));

        if ($order->paid_at) {
            $events->push([
                'id' => 'paid',
                'stage' => 'order',
                'status' => 'paid',
                'created_at' => Carbon::createFromTimestamp((int) $order->paid_at, config('app.timezone'))->toIso8601String(),
            ]);
        }

        return $events->sortBy('created_at', SORT_STRING, true)->values();
    }

    public static function forPurchase(string $id): Collection
    {
        abort_unless(DB::table('ip_jobs')->where('id', $id)->exists(), 404);

        return self::timeline(DB::table('ip_operation_history')->where('purchase_job_id', $id));
    }

    private static function timeline(Builder $query): Collection
    {
        return $query->orderByDesc('created_at')->orderByDesc('id')->get([
            'id', 'purchase_job_id', 'stage', 'status', 'message', 'vendor_code', 'http_status', 'created_at',
        ])->map(function (object $event): array {
            $event->created_at = Carbon::parse($event->created_at)->toIso8601String();

            return (array) $event;
        });
    }
}
