<?php

namespace App\Models;

use App\Tenancy\BusinessSchedule;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'timezone',
    ];

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @return HasMany<BusinessHour, $this>
     */
    public function businessHours(): HasMany
    {
        return $this->hasMany(BusinessHour::class)
            ->orderBy('day_of_week')
            ->orderBy('opens_at');
    }

    /**
     * When this tenant is open.
     *
     * Not cached on the model: a schedule that changed mid-request would go
     * unnoticed, and building one is a single small query.
     */
    public function schedule(): BusinessSchedule
    {
        return new BusinessSchedule($this);
    }
}
