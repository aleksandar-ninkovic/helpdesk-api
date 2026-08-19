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
}
