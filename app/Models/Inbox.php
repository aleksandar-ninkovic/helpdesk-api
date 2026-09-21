<?php

namespace App\Models;

use App\Enums\AssignmentStrategy;
use App\Enums\Channel;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\InboxFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Inbox extends Model
{
    /** @use HasFactory<InboxFactory> */
    use BelongsToTenant, HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'channel',
        'address',
        'signature',
        'assignment_strategy',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => Channel::class,
            'assignment_strategy' => AssignmentStrategy::class,
        ];
    }

    /**
     * @return HasMany<Conversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /**
     * Agents explicitly granted access. Admins reach every inbox in their
     * tenant without appearing here: see InboxPolicy.
     *
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }
}
