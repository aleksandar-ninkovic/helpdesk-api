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
        'legal_name',
        'slug',
        'timezone',
        'support_email',
        'support_phone',
        'website_url',
        'address',
    ];

    /**
     * The name to put in front of customers.
     *
     * Falls back to the workspace name, because most tenants will never set
     * this and "Acme" at the foot of an email is fine — the column exists for
     * the ones where it is not.
     */
    public function publicName(): string
    {
        return filled($this->legal_name) ? $this->legal_name : (string) $this->name;
    }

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
