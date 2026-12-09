<?php

namespace Plugin\RealName\Models;

use Illuminate\Database\Eloquent\Model;

class Pending extends Model
{
    protected $table = 'real_name_pending';
    protected $primaryKey = 'verify_id';
    public $incrementing = false;
    public $timestamps = false;
    protected $keyType = 'string';

    protected $fillable = [
        'verify_id',
        'panel_user_id',
        'oauth_state',
        'real_name',
        'id_number_hash',
        'id_number_mask',
        'created_at',
        'expires_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'expires_at' => 'datetime',
    ];
}
