<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\InvitationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A pending offer of an account inside a tenant. Accepting one is the only
 * way a user is created — there is no self-registration.
 */
class Invitation extends Model
{
    /** @use HasFactory<InvitationFactory> */
    use BelongsToTenant, HasFactory;

    /** How long an invitation stays usable. */
    public const LIFETIME_DAYS = 7;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'email',
        'role',
        'token_hash',
        'invited_by_id',
        'expires_at',
        'accepted_at',
    ];

    /**
     * Never serialised: it's the credential, and the resource layer has no
     * reason to be trusted not to leak it.
     *
     * @var list<string>
     */
    protected $hidden = ['token_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    /**
     * Generates the plaintext token and stores only its hash. The caller gets
     * the plaintext once, to put in the email; it's unrecoverable after that.
     *
     * @return array{0: self, 1: string} the invitation and its plaintext token
     */
    public static function issue(string $email, UserRole $role, ?User $invitedBy = null): array
    {
        $token = Str::random(48);

        $invitation = static::create([
            'email' => $email,
            'role' => $role,
            'token_hash' => static::hashToken($token),
            'invited_by_id' => $invitedBy?->getKey(),
            'expires_at' => now()->addDays(static::LIFETIME_DAYS),
        ]);

        return [$invitation, $token];
    }

    /**
     * Plain SHA-256 rather than a password hash: the token is 48 random
     * characters, so there's nothing to brute force, and a deterministic
     * digest is what allows the lookup to be indexed.
     */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Whether this invitation can still be accepted.
     *
     * @return bool false once accepted and false once expired — the two ways
     *              a token stops being a credential
     */
    public function isPending(): bool
    {
        return $this->accepted_at === null && $this->expires_at->isFuture();
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('accepted_at')->where('expires_at', '>', now());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_id');
    }
}
