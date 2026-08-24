<?php

namespace App\Policies;

use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\User;

/**
 * A conversation inherits its permissions from the inbox it arrived in, so
 * every check here defers to InboxPolicy rather than restating the rule.
 */
class ConversationPolicy
{
    /** Injected rather than newed up, so the inbox rule has exactly one home. */
    public function __construct(private InboxPolicy $inboxes) {}

    /** The listing is narrowed by Conversation::scopeVisibleTo instead. */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /** Readable if the inbox it arrived in is readable. */
    public function view(User $user, Conversation $conversation): bool
    {
        return $this->inboxes->view($user, $conversation->inbox);
    }

    /** Starting a conversation needs the same access as reading one in that inbox. */
    public function createIn(User $user, Inbox $inbox): bool
    {
        return $this->inboxes->view($user, $inbox);
    }

    /** Changing status, priority or assignee — the same access as reading it. */
    public function update(User $user, Conversation $conversation): bool
    {
        return $this->view($user, $conversation);
    }

    /** Covers both public replies and internal notes. */
    public function reply(User $user, Conversation $conversation): bool
    {
        return $this->view($user, $conversation);
    }
}
