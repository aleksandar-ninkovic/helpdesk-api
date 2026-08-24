<?php

namespace App\Models;

use App\Enums\MessageVisibility;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\MessageFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Message extends Model
{
    /** @use HasFactory<MessageFactory> */
    use BelongsToTenant, HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'conversation_id',
        'source_message_id',
        'visibility',
        'body_text',
        'body_html',
        'channel_metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'visibility' => MessageVisibility::class,
            'channel_metadata' => 'array',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * Registers the model events this class maintains.
     *
     * Only invariants belong here. Announcements — the things that send mail
     * or index a document — come from App\Actions\RecordMessage instead, so
     * that a factory creating a row in a test cannot trigger them.
     */
    protected static function booted(): void
    {
        static::created(function (self $message) {
            // Keeps the denormalised sort key on conversations honest. Done
            // here rather than in a controller so every path that creates a
            // message — API, seeder, future mail ingestion — maintains it.
            // Internal notes count: the list is ordered by last activity, not
            // by what the contact last saw.
            $message->conversation()->update([
                'last_message_at' => $message->created_at,
            ]);
        });
    }

    /**
     * @return BelongsTo<Conversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * @return HasMany<Attachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    /**
     * A Contact for inbound mail, a User for an agent's reply or note.
     *
     * @return MorphTo<Model, $this>
     */
    public function author(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopePublic(Builder $query): void
    {
        $query->where('visibility', MessageVisibility::Public);
    }
}
