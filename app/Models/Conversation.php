<?php

namespace App\Models;

use App\Enums\ConversationPriority;
use App\Enums\ConversationStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasTags;
use Database\Factories\ConversationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    /** @use HasFactory<ConversationFactory> */
    use BelongsToTenant, HasFactory, HasTags;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'inbox_id',
        'contact_id',
        'merged_into_id',
        'assignee_id',
        'subject',
        'status',
        'priority',
        'last_message_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ConversationStatus::class,
            'priority' => ConversationPriority::class,
            'last_message_at' => 'datetime',
            'snoozed_until' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Inbox, $this>
     */
    public function inbox(): BelongsTo
    {
        return $this->belongsTo(Inbox::class);
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * Restrict to inboxes this user may work. Admins see their whole tenant;
     * agents see only inboxes they're a member of.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->hasFullTenantAccess()) {
            return;
        }

        $query->whereIn('inbox_id', $user->inboxes()->select('inboxes.id'));
    }

    /**
     * The conversation this one was folded into, if it was.
     *
     * @return BelongsTo<Conversation, $this>
     */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'merged_into_id');
    }

    /** Whether this is a tombstone left behind by a merge. */
    public function isMerged(): bool
    {
        return $this->merged_into_id !== null;
    }

    /**
     * Follows the merge chain to the conversation that actually holds the
     * messages now.
     *
     * Iterative rather than recursive, and bounded: A merged into B merged
     * into C is legitimate, but a cycle would hang the request, and this runs
     * on the inbound mail path where nobody is watching.
     */
    public function resolveMerged(): self
    {
        $conversation = $this;
        $seen = [];

        while ($conversation->merged_into_id !== null) {
            if (isset($seen[$conversation->merged_into_id])) {
                break;
            }

            $seen[$conversation->merged_into_id] = true;
            $next = $conversation->mergedInto;

            if ($next === null) {
                break;
            }

            $conversation = $next;
        }

        return $conversation;
    }

    /**
     * Conversations a person would expect to see in a list.
     *
     * Tombstones are excluded: their messages live on the winner now, so
     * showing them would be showing an empty thread.
     *
     * @param  Builder<$this>  $query
     */
    /**
     * Who asked for this conversation back, and is owed the reminder.
     *
     * @return BelongsTo<User, $this>
     */
    public function snoozedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'snoozed_by_id');
    }

    /**
     * Conversations whose snooze has come due.
     *
     * Deliberately not scoped to a tenant. The scheduler asks this once a
     * minute across the whole installation and then acts tenant by tenant, so
     * narrowing here would mean one query per tenant per minute for a table
     * that only ever has a handful of due rows.
     */
    public function scopeSnoozeDue(Builder $query, ?\DateTimeInterface $at = null): void
    {
        $query->where('status', ConversationStatus::Snoozed)
            ->whereNotNull('snoozed_until')
            ->where('snoozed_until', '<=', $at ?? now());
    }

    public function scopeNotMerged(Builder $query): void
    {
        $query->whereNull('merged_into_id');
    }
}
