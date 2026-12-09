<?php

namespace Plugin\IpExits\Models;

use App\Models\Plan;
use App\Models\Server;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FulfillmentPolicy extends Model
{
    public const MANUAL = 'manual';
    public const AUTOMATIC = 'automatic';

    protected $table = 'ip_fulfillment_policies';
    protected $fillable = ['name', 'server_id', 'mode', 'provider_id', 'country', 'city', 'days', 'product', 'business'];
    protected $casts = ['server_id' => 'integer', 'days' => 'integer'];

    public function purchaseSettings(): array
    {
        return $this->only(['provider_id', 'country', 'city', 'days', 'product', 'business']);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function planOptions(): HasMany
    {
        return $this->hasMany(PlanOption::class)->whereIn('plan_id', Plan::query()->select('id'));
    }
}
