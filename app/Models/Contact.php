<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasTags;
use Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Someone outside the tenant who writes in. Never authenticates, which is
 * why they aren't a User.
 */
class Contact extends Model
{
    /** @use HasFactory<ContactFactory> */
    use BelongsToTenant, HasFactory, HasTags;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'email',
        'name',
    ];

    /**
     * @return HasMany<Conversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /**
     * @return MorphMany<Message, $this>
     */
    public function messages(): MorphMany
    {
        return $this->morphMany(Message::class, 'author');
    }
}
