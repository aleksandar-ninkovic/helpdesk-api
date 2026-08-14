<?php

namespace Database\Factories;

use App\Enums\ConversationPriority;
use App\Enums\ConversationStatus;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Conversation>
 */
class ConversationFactory extends Factory
{
    /**
     * The nested factories inherit whatever tenant TenantContext currently
     * holds, so build these inside TenantContext::runFor() to keep a
     * conversation and its inbox and contact in the same tenant.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'inbox_id' => Inbox::factory(),
            'contact_id' => Contact::factory(),
            'assignee_id' => null,
            'subject' => fake()->sentence(),
            'status' => ConversationStatus::Open,
            'priority' => ConversationPriority::Normal,
            'last_message_at' => now(),
        ];
    }

    public function inInbox(Inbox $inbox): static
    {
        return $this->state(fn () => ['inbox_id' => $inbox->id]);
    }

    public function from(Contact $contact): static
    {
        return $this->state(fn () => ['contact_id' => $contact->id]);
    }

    public function assignedTo(User $user): static
    {
        return $this->state(fn () => ['assignee_id' => $user->id]);
    }

    public function status(ConversationStatus $status): static
    {
        return $this->state(fn () => ['status' => $status]);
    }
}
