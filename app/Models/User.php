<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Models\Concerns\BelongsToTenant;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use LogicException;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use BelongsToTenant, HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'name',
        'first_name',
        'last_name',
        'email',
        'phone',
        'email_notifications',
        'accepts_assignments',
        'password',
        'role',
        'deactivated_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'deactivated_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'email_notifications' => 'boolean',
            'accepts_assignments' => 'boolean',
        ];
    }

    /**
     * Registers the invariants this model enforces on every write path,
     * including seeders and jobs that bypass request validation.
     */
    protected static function booted(): void
    {
        // Registered here rather than on `saving`, which fires *before*
        // `creating`, and `creating` is where BelongsToTenant stamps
        // tenant_id. Listeners registered in booted() run after trait boots,
        // so by this point the stamp has happened.
        static::creating(fn (self $user) => $user->assertRoleMatchesTenancy());
        static::updating(fn (self $user) => $user->assertRoleMatchesTenancy());
    }

    /**
     * Platform staff belong to no tenant; every other role must belong to one.
     * A last line behind request validation, to catch seeders and jobs.
     *
     * @throws LogicException
     */
    public function assertRoleMatchesTenancy(): void
    {
        $needsTenant = $this->role->isTenantRole();

        if ($needsTenant && $this->tenant_id === null) {
            throw new LogicException("Role [{$this->role->value}] requires a tenant.");
        }

        if (! $needsTenant && $this->tenant_id !== null) {
            throw new LogicException("Role [{$this->role->value}] must not belong to a tenant.");
        }
    }

    /**
     * Whether this person can still sign in.
     *
     * @return bool false once deactivated, which is removal here, since
     *              deleting would strip authorship from every message
     */
    public function isActive(): bool
    {
        return $this->deactivated_at === null;
    }

    /**
     * The parts of a name, for the templates that address people by one.
     *
     * Both fall back to splitting `name` on the first space rather than
     * returning nothing, so a person who never filled the fields in still gets
     * a sensible signature. The columns exist to let someone correct that
     * guess, not to be the only source of an answer.
     */
    public function firstName(): string
    {
        return filled($this->first_name)
            ? $this->first_name
            : Str::before(trim((string) $this->name), ' ');
    }

    /** Empty for a person with one name, which is a real thing to be. */
    public function lastName(): string
    {
        if (filled($this->last_name)) {
            return $this->last_name;
        }

        $name = trim((string) $this->name);

        return Str::contains($name, ' ') ? Str::after($name, ' ') : '';
    }

    /**
     * People who can still be given work. Used by the assignee picker, and
     * deliberately the default for listing users: the set that includes
     * deactivated people is the one a caller has to ask for.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('deactivated_at');
    }

    /** Owner or admin: everything in the tenant, not only assigned inboxes. */
    public function hasFullTenantAccess(): bool
    {
        return $this->role->grantsFullTenantAccess();
    }

    /** The single account that cannot be acted on by anyone, including itself. */
    public function isOwner(): bool
    {
        return $this->role === UserRole::Owner;
    }

    /** Platform staff, who belong to no tenant and operate on the central domain. */
    public function isPlatformAdmin(): bool
    {
        return $this->role === UserRole::PlatformAdmin;
    }

    /**
     * Inboxes this agent has been granted. Not meaningful for owners and
     * admins, who reach every inbox in their tenant regardless: check
     * hasFullTenantAccess() first rather than reading anything into an
     * empty membership list.
     *
     * @return BelongsToMany<Inbox, $this>
     */
    public function inboxes(): BelongsToMany
    {
        return $this->belongsToMany(Inbox::class)->withTimestamps();
    }

    /**
     * This tenant's notifications for this person, newest first.
     *
     * Overridden from HasDatabaseNotifications, which hardcodes the framework's
     * DatabaseNotification: a model with no tenant column and no global scope.
     * Redeclaring it here is what makes App\Models\Notification the class both
     * the reads *and* the database channel's writes go through, so tenant_id is
     * stamped on the way in and filtered on the way out.
     *
     * readNotifications() and unreadNotifications() call this, so they follow.
     *
     * @return MorphMany<Notification, $this>
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(Notification::class, 'notifiable')->latest();
    }

    /**
     * @return HasMany<Conversation, $this>
     */
    public function assignedConversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'assignee_id');
    }
}
