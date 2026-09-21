<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the person who snoozed a conversation that it is back.
 *
 * Primitives only, for the same reason as NewMessageNotification: a queued
 * notification serialises whatever it holds, and a model in the payload
 * couples the worker to this application's classes.
 */
class SnoozeEndedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $tenantSlug,
        public int $conversationId,
        public string $subject,
    ) {}

    /**
     * In-app always; email only if this person asked for it.
     *
     * The same rule as every other notification here, read from the same
     * column, so a single preference governs all of them rather than each
     * feature growing its own switch.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable->email_notifications === true
            ? ['database', 'mail']
            : ['database'];
    }

    /**
     * Ids and the subject only, no body and no names.
     *
     * Keeps this table out of the personal-data inventory, the same way the
     * audit log and the new-message notification are kept out of it.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'subject' => $this->subject,
        ];
    }

    /** A reminder is only useful if it links straight to the thread. */
    public function toMail(object $notifiable): MailMessage
    {
        $url = sprintf(
            'https://%s.%s/conversations/%d',
            $this->tenantSlug,
            config('tenancy.central_domains')[0],
            $this->conversationId,
        );

        return (new MailMessage)
            ->subject(__('helpdesk.agent.snooze_ended.subject_prefix').$this->subject)
            ->greeting(__('helpdesk.agent.new_message.greeting'))
            ->line(__('helpdesk.agent.snooze_ended.line'))
            ->action(__('helpdesk.agent.snooze_ended.action'), $url);
    }
}
