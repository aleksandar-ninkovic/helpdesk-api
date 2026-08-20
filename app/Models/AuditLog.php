<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\AuditLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Auth;

/**
 * One privileged thing that happened, and who did it.
 *
 * Append-only and never personal: ids, an action name and a time. That
 * constraint is what lets an erasure request coexist with a table nobody is
 * allowed to rewrite — erasing a person deletes the rows this points at and
 * leaves the log true but non-identifying.
 *
 * @property ?int $tenant_id
 * @property AuditAction $action
 * @property ?array<string, mixed> $meta
 */
class AuditLog extends Model
{
    /** @use HasFactory<AuditLogFactory> */
    use BelongsToTenant, HasFactory;

    /** Written once, never revised, so there is nothing for an updated_at to say. */
    const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = ['action', 'meta'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => AuditAction::class,
            'meta' => 'array',
        ];
    }

    /**
     * Who did it — a User, or null when the system acted on its own.
     *
     * @return MorphTo<Model, $this>
     */
    public function actor(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * What it was done to.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Records that something happened.
     *
     * The actor defaults to whoever is authenticated, because every call site
     * that passed it explicitly would be passing the same thing, and the one
     * that forgot would write a system entry for a human action — a silent
     * wrong answer rather than a missing one. Pass null deliberately for work
     * the system genuinely did alone.
     *
     * $meta is ids, enum values and counts. Never a name, an address or a
     * body: this is the one column through which personal data could reach a
     * table that must never hold any, so each caller decides what goes in
     * rather than forwarding whatever it happens to be holding.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function record(
        AuditAction $action,
        ?Model $subject = null,
        array $meta = [],
        ?Model $actor = null,
        bool $system = false,
    ): self {
        $actor ??= $system ? null : Auth::user();

        $entry = new self([
            'action' => $action,
            'meta' => $meta === [] ? null : $meta,
        ]);

        if ($actor !== null) {
            $entry->actor()->associate($actor);
        }

        if ($subject !== null) {
            $entry->subject()->associate($subject);
        }

        $entry->save();

        return $entry;
    }
}
