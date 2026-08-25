<?php

namespace App\Enums;

/**
 * What an audit entry says happened.
 *
 * A closed set rather than free-form strings, because the log is read by
 * filtering on this column and a typo would silently create a category nobody
 * queries. Names are `subject.verb_past`, so the prefix groups them and the
 * tense makes clear these are records of things that already happened, not
 * commands.
 *
 * Two questions decide whether something belongs here: would a tenant admin be
 * asked to account for it, and is it invisible afterwards? Sending a reply
 * fails the second — the message is its own evidence. Revoking an invitation
 * passes both: it leaves nothing behind but its absence.
 */
enum AuditAction: string
{
    /** Who can reach what. */
    case UserRoleChanged = 'user.role_changed';
    case UserDeactivated = 'user.deactivated';
    case UserReactivated = 'user.reactivated';
    case InvitationIssued = 'invitation.issued';
    case InvitationRevoked = 'invitation.revoked';
    case InvitationAccepted = 'invitation.accepted';

    /** How the tenant is set up. */
    case InboxCreated = 'inbox.created';
    case InboxUpdated = 'inbox.updated';
    case InboxDeleted = 'inbox.deleted';
    case TagDeleted = 'tag.deleted';
    case TagMerged = 'tag.merged';
    case ConversationMerged = 'conversation.merged';
    case BusinessHoursUpdated = 'business_hours.updated';
    case TenantProfileUpdated = 'tenant.profile_updated';
    case CannedResponsePromoted = 'canned_response.promoted';
    case CannedResponseDeleted = 'canned_response.deleted';
}
