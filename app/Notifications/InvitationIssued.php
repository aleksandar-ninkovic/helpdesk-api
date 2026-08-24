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

    /**
     * @param  string  $token  the plaintext, which exists only in transit —
     *                         the database keeps a hash
     */
    public function __construct(
        public string $tenantName,
        public string $tenantSlug,
        public UserRole $role,
        /** The plaintext; the database holds only its hash. */
        public string $token,
    ) {}

    /** Named constructor, so the call site reads as what it is at the point of sending. */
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

    /**
     * The invitation email, carrying the accept link.
     *
     * The link points at the tenant's own subdomain, because the token is only
     * resolvable there — TenantScope makes it invisible everywhere else.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $url = sprintf(
            'https://%s.%s/invitations/%s',
            $this->tenantSlug,
            config('tenancy.central_domains')[0],
            $this->token,
        );

        return (new MailMessage)
            ->subject(__('helpdesk.invitation.subject', ['tenant' => $this->tenantName]))
            ->greeting(__('helpdesk.invitation.greeting'))
            ->line(__('helpdesk.invitation.line', [
                'tenant' => $this->tenantName,
                'role' => $this->role->value,
            ]))
            ->action(__('helpdesk.invitation.action'), $url)
            ->line(__('helpdesk.invitation.expiry', ['days' => Invitation::LIFETIME_DAYS]))
            ->line(__('helpdesk.invitation.unexpected'));
    }
}
