<?php

namespace App\Models;

use App\Domain\Services\ServiceCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Service extends Model
{
    protected $fillable = ['type', 'name', 'version', 'container', 'host_port', 'credentials', 'managed'];

    protected $casts = [
        'credentials' => 'encrypted:array',
        'managed' => 'boolean',
        'host_port' => 'integer',
    ];

    public function databases(): HasMany
    {
        return $this->hasMany(ServiceDatabase::class);
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class)->withPivot('service_database_id')->withTimestamps();
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ServiceCatalog::get($this->type);
    }

    public function category(): string
    {
        return $this->definition()['category'];
    }

    public function credential(string $key): ?string
    {
        return $this->credentials[$key] ?? null;
    }
}
