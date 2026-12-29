<?php

namespace Plugin\IpExits\Models;

use App\Models\Plan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanOption extends Model
{
    protected $table = 'ip_plan_options';
    protected $primaryKey = 'plan_id';
    public $incrementing = false;

    protected $fillable = ['plan_id', 'fulfillment_policy_id', 'countries'];

    protected $casts = ['fulfillment_policy_id' => 'integer', 'countries' => 'array'];

    /** Count a plan once per policy, even when several countries use it. */
    public static function policyPlanCounts(): array
    {
        $counts = [];
        $bindings = self::whereIn('plan_id', Plan::select('id'))->get(['fulfillment_policy_id', 'countries']);
        foreach ($bindings as $binding) {
            $ids = [$binding->fulfillment_policy_id, ...array_column($binding->countries ?? [], 'fulfillment_policy_id')];
            foreach (array_unique(array_filter($ids)) as $id) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    public function fulfillmentPolicy(): BelongsTo
    {
        return $this->belongsTo(FulfillmentPolicy::class);
    }
}
