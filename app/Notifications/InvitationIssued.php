<?php

namespace App\Notifications;

use App\Models\Invitation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent on demand rather than queued: there is no queue yet. Add ShouldQueue
 * when RabbitMQ lands, so a slow mail server stops holding up the request.
 */
class InvitationIssued extends Notification
{
    /**
     * @param  string  $token  the plaintext, which exists only here and in the
     *                         resulting email — the database holds a hash
     */
    public function __construct(
        public Invitation $invitation,
        public string $token,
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
        $tenant = $this->invitation->tenant;
        $url = sprintf(
            'https://%s.%s/invitations/%s',
            $tenant->slug,
            config('tenancy.central_domains')[0],
            $this->token,
        );

        return (new MailMessage)
            ->subject("You've been invited to {$tenant->name}")
            ->greeting('Hello')
            ->line("You've been invited to join {$tenant->name} as a {$this->invitation->role->value}.")
            ->action('Accept invitation', $url)
            ->line('This invitation expires in '.Invitation::LIFETIME_DAYS.' days.')
            ->line("If you weren't expecting this, you can ignore it.");
    }
}
