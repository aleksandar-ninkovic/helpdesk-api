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
     * In-app always; email only if this person asked for it.
     *
     * Off by default deliberately: an agent lives in this application all day,
     * and mailing them about something already on their screen is noise. Email
     * is the fallback for when they are not here.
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
     * What the notification list is built from.
     *
     * Ids and the author's name only — no message body. The list resolves the
     * conversation at read time, the way the audit log resolves its actor, so
     * this table stays out of the personal-data inventory and an erased
     * contact disappears from it without anything being rewritten.
     *
     * The subject is here rather than resolved because it is already carried
     * for the mail body, and a notification whose subject changed after the
     * fact would be confusing rather than accurate.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'subject' => $this->subject,
            'author_name' => $this->authorName,
            'visibility' => $this->visibility->value,
        ];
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
