<?php

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\ConversationActivity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConversationActivity>
 */
class ConversationActivityFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'conversation_id' => Conversation::factory(),
            'type' => ConversationActivity::TYPE_MESSAGE_RECORDED,
            'meta' => null,
        ];
    }
}
