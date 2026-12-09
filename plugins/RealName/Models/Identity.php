<?php

namespace Plugin\RealName\Models;

use Illuminate\Database\Eloquent\Model;

class Identity extends Model
{
    protected $table = 'real_name_identities';
    protected $primaryKey = 'panel_user_id';
    public $incrementing = false;
    public $timestamps = false;

    protected $fillable = [
        'panel_user_id',
        'real_name',
        'id_number_hash',
        'id_number_mask',
        'verified_at',
    ];

    protected $casts = [
        'verified_at' => 'datetime',
    ];
}
