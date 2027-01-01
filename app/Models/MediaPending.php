<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MediaPending extends Model
{
    protected $table = 'media_pending';

    public $timestamps = false;

    protected $fillable = [
        'path',
        'created_at',
        'attempts',
        'last_error',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'attempts' => 'integer',
    ];
}
