<?php

namespace App\Notifications;

use App\Enums\UserRole;
use App\Models\Invitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Queued, so a slow mail server no longer holds up the request that issued
 * the invitation.
 *
 * Carries primitives rather than the Invitation model, for a reason specific
 * to where it's sent from: tenant provisioning runs on the central domain,
 * where no tenant is resolved, so the payload carries a null tenant and a
 * worker re-reading the invitation by id would do it unscoped. Copying what
 * the mail needs at dispatch sidesteps that, and keeps the plaintext token —
 * which exists nowhere else — out of a database round trip.
 */
class InvitationIssued extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $tenantName,
        public string $tenantSlug,
        public UserRole $role,
        /** The plaintext; the database holds only its hash. */
        public string $token,
    ) {}

    public static function for(Invitation $invitation, string $token): self
    {
        return new self(
            tenantName: $invitation->tenant->name,
            tenantSlug: $invitation->tenant->slug,
            role: $invitation->role,
            token: $token,
        );
    }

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
            'https://%s.%s/invitations/%s',
            $this->tenantSlug,
            config('tenancy.central_domains')[0],
            $this->token,
        );

        return (new MailMessage)
            ->subject("You've been invited to {$this->tenantName}")
            ->greeting('Hello')
            ->line("You've been invited to join {$this->tenantName} as a {$this->role->value}.")
            ->action('Accept invitation', $url)
            ->line('This invitation expires in '.Invitation::LIFETIME_DAYS.' days.')
            ->line("If you weren't expecting this, you can ignore it.");
    }
}
