<?php

namespace App\Notifications;

use App\Enums\MessageVisibility;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Primitives only, for the same reason as MessageRecorded: a queued
 * notification serialises whatever it holds, and a model in the payload
 * couples the worker to this application's classes.
 */
class NewMessageNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  Message  $message  already loaded, since the listener has it */
    public function __construct(
        public string $tenantSlug,
        public int $conversationId,
        public string $subject,
        public string $authorName,
        public string $preview,
        public MessageVisibility $visibility,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Tells a colleague there is something new on a conversation.
     *
     * Carries a short preview and a link to the thread rather than the whole
     * message — enough to judge whether it needs picking up now, without
     * putting a full copy of the body in a second inbox.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $url = sprintf(
            'https://%s.%s/conversations/%d',
            $this->tenantSlug,
            config('tenancy.central_domains')[0],
            $this->conversationId,
        );

        $isNote = $this->visibility === MessageVisibility::Internal;

        return (new MailMessage)
            ->subject(($isNote ? __('helpdesk.agent.new_message.subject_note_prefix') : '').$this->subject)
            ->greeting(__('helpdesk.agent.new_message.greeting'))
            ->line(__($isNote
                ? 'helpdesk.agent.new_message.note_line'
                : 'helpdesk.agent.new_message.reply_line', ['name' => $this->authorName]))
            ->line(Str::limit($this->preview, 200))
            ->action(__('helpdesk.agent.new_message.action'), $url);
    }
}
