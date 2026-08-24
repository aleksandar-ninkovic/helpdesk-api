<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property ?int $user_id null for a response the whole tenant shares
 * @property string $name
 * @property ?string $shortcode
 * @property string $body
 */
class CannedResponse extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = ['user_id', 'name', 'shortcode', 'body'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Whether this is the tenant's wording rather than one agent's.
     *
     * @return bool true when it belongs to nobody in particular, which is how
     *              a shared response is stored
     */
    public function isShared(): bool
    {
        return $this->user_id === null;
    }

    /**
     * The tenant's shared responses plus this agent's own.
     *
     * Everyone sees the shared set, including admins — an admin has no reason
     * to read another agent's private shorthand, and nothing here needs them
     * to.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where(function (Builder $query) use ($user) {
            $query->whereNull('user_id')->orWhere('user_id', $user->getKey());
        });
    }
}
