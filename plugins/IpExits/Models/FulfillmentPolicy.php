<?php

namespace Plugin\IpExits\Models;

use App\Models\Plan;
use App\Models\ServerMachine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FulfillmentPolicy extends Model
{
    public const MANUAL = 'manual';
    public const AUTOMATIC = 'automatic';
    public const PROCUREMENT = 'procurement';
    public const RANDOM_INVENTORY = 'random_inventory';

    protected $table = 'ip_fulfillment_policies';
    protected $fillable = ['name', 'machine_id', 'mode', 'source', 'egress_machine_id', 'provider_id', 'country', 'city', 'days', 'product', 'business'];
    protected $casts = ['machine_id' => 'integer', 'days' => 'integer'];

    public function purchaseSettings(): array
    {
        return $this->only(['provider_id', 'country', 'city', 'days', 'product', 'business']);
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(ServerMachine::class);
    }

    public function planOptions(): HasMany
    {
        return $this->hasMany(PlanOption::class)->whereIn('plan_id', Plan::query()->select('id'));
    }
}
