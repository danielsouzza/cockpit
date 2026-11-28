<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DiscoveredProject extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'path',
        'dismissed_at',
    ];

    protected $casts = [
        'dismissed_at' => 'datetime',
    ];
}
