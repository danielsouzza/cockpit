<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceDatabase extends Model
{
    protected $fillable = ['service_id', 'name', 'username', 'password'];

    protected $casts = ['password' => 'encrypted'];

    protected $hidden = ['password'];

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
