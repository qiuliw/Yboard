<?php

namespace Plugin\LemonSupport;

use Illuminate\Database\Eloquent\Model;

class SupportMessage extends Model
{
    protected $table = 'lemon_support_messages';

    protected $guarded = ['id'];

    protected $casts = ['is_read' => 'boolean'];
}
