<?php

namespace Database\Factories;

use App\Enums\MessageVisibility;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Message>
 */
class MessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'conversation_id' => Conversation::factory(),
            'author_type' => 'contact',
            'author_id' => Contact::factory(),
            'visibility' => MessageVisibility::Public,
            'body_text' => fake()->paragraph(),
            'body_html' => null,
            'channel_metadata' => null,
        ];
    }

    public function inConversation(Conversation $conversation): static
    {
        return $this->state(fn () => ['conversation_id' => $conversation->id]);
    }

    /** Inbound: written by the person outside the tenant. */
    public function fromContact(Contact $contact): static
    {
        return $this->state(fn () => [
            'author_type' => 'contact',
            'author_id' => $contact->id,
        ]);
    }

    /** Outbound: an agent's reply. */
    public function fromUser(User $user): static
    {
        return $this->state(fn () => [
            'author_type' => 'user',
            'author_id' => $user->id,
        ]);
    }

    /** A note for colleagues; never leaves the tenant. */
    public function internal(): static
    {
        return $this->state(fn () => ['visibility' => MessageVisibility::Internal]);
    }
}
