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
            ->subject(($isNote ? '[Note] ' : '').$this->subject)
            ->greeting('Hello')
            ->line($isNote
                ? "{$this->authorName} left an internal note:"
                : "{$this->authorName} added a message:")
            ->line(Str::limit($this->preview, 200))
            ->action('Open conversation', $url);
    }
}
