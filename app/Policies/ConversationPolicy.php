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
    public function __construct(private InboxPolicy $inboxes) {}

    /** The listing is narrowed by Conversation::scopeVisibleTo instead. */
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Conversation $conversation): bool
    {
        return $this->inboxes->view($user, $conversation->inbox);
    }

    public function createIn(User $user, Inbox $inbox): bool
    {
        return $this->inboxes->view($user, $inbox);
    }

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
