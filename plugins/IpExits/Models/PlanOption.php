<?php

namespace Plugin\IpExits\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanOption extends Model
{
    protected $table = 'ip_plan_options';
    protected $primaryKey = 'plan_id';
    public $incrementing = false;

    protected $fillable = ['plan_id', 'fulfillment_policy_id'];

    protected $casts = ['fulfillment_policy_id' => 'integer'];

    public function fulfillmentPolicy(): BelongsTo
    {
        return $this->belongsTo(FulfillmentPolicy::class);
    }
}
