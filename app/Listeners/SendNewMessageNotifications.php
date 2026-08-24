<?php

namespace App\Listeners;

use App\Events\MessageRecorded;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Notifications\NewMessageNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Tells the people responsible for a conversation that it moved.
 *
 * Runs on the queue, so it relies on QueueTenancy having restored the tenant
 * before handle() — every query below is tenant-scoped through that, and none
 * of them mention tenant_id.
 */
class SendNewMessageNotifications implements ShouldQueue
{
    /**
     * Notifies the colleagues who should know about a new message.
     *
     * Recipients are worked out here rather than in the event, so the rule can
     * change without every consumer of MessageRecorded changing with it.
     */
    public function handle(MessageRecorded $event): void
    {
        $conversation = Conversation::with('inbox')->find($event->conversationId);
        $message = Message::with('author')->find($event->messageId);

        // Either could be gone by the time the worker gets here.
        if ($conversation === null || $message === null) {
            return;
        }

        $recipients = $this->recipients($event, $conversation);

        if ($recipients->isEmpty()) {
            return;
        }

        Notification::send($recipients, new NewMessageNotification(
            tenantSlug: $conversation->tenant->slug,
            conversationId: $conversation->id,
            subject: $conversation->subject ?? 'Conversation',
            authorName: $message->author?->name ?? 'Someone',
            preview: $message->body_text,
            visibility: $message->visibility,
        ));
    }

    /**
     * The assignee if there is one, otherwise everyone who works that inbox —
     * never the person who just wrote it.
     *
     * Owners and admins reach every inbox by role rather than by membership,
     * so they are not included here. That's deliberate: reaching an inbox and
     * wanting a mail about every message in it are different things.
     *
     * @return Collection<int, User>
     */
    private function recipients(MessageRecorded $event, Conversation $conversation): Collection
    {
        $recipients = $conversation->assignee_id !== null
            ? User::query()->whereKey($conversation->assignee_id)->get()
            : $conversation->inbox->members()->get();

        // Only agents author messages; an inbound one from a contact excludes
        // nobody, since the contact was never a recipient to begin with.
        if ($event->authoredByAgent()) {
            $recipients = $recipients->reject(
                fn (User $user) => $user->getKey() === $event->authorId
            );
        }

        return $recipients->values();
    }
}
