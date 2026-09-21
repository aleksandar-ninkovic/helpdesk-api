<?php

namespace App\Actions;

use App\Enums\AssignmentStrategy;
use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Gives an unowned conversation an owner, according to its inbox's strategy.
 *
 * Only ever picks for a conversation that has nobody: this never takes one
 * away from an agent who already holds it, and never overrides a manual
 * assignment. An inbox set to manual is left alone entirely.
 *
 * Deliberately silent about failure. No eligible member is a normal state, not
 * an error — an inbox with nobody in it, or a team all on leave, leaves the
 * conversation unassigned, which is where it would have sat anyway and is
 * visible on the "Unassigned" filter. Throwing would abort an inbound email
 * over a staffing question.
 */
class AutoAssignConversation
{
    /**
     * Assigns the conversation if it needs and can have an owner.
     *
     * @return ?User whoever was picked, or null when nothing was assigned,
     *               which callers are free to ignore
     */
    public function __invoke(Conversation $conversation): ?User
    {
        if ($conversation->assignee_id !== null) {
            return null;
        }

        if (! $conversation->inbox->assignment_strategy->isAutomatic()) {
            return null;
        }

        return DB::transaction(function () use ($conversation) {
            // The rotation cursor is read and written here, and two inbound
            // emails to the same inbox can be processed by two workers at the
            // same instant. Without the lock both read the same cursor and
            // hand the next two conversations to the same person, which is the
            // one bug round-robin exists to not have.
            $inbox = Inbox::query()
                ->whereKey($conversation->inbox_id)
                ->lockForUpdate()
                ->first();

            if ($inbox === null) {
                return null;
            }

            $rotation = $this->rotation($inbox);

            if ($rotation->isEmpty()) {
                return null;
            }

            $chosen = $inbox->assignment_strategy === AssignmentStrategy::LeastBusy
                ? $this->leastBusy($rotation)
                : $rotation->first();

            $conversation->assignee_id = $chosen->id;
            $conversation->save();

            $inbox->last_assigned_user_id = $chosen->id;
            $inbox->save();

            return $chosen;
        });
    }

    /**
     * The inbox's eligible members, ordered so the next turn is first.
     *
     * Members only. Admins reach every inbox without being members, which is
     * right for permission and wrong for assignment: being able to open an
     * inbox is not the same as working it, and an owner who never touches
     * support should not be handed a third of the queue.
     *
     * @return Collection<int, User>
     */
    private function rotation(Inbox $inbox): Collection
    {
        /** @var Collection<int, User> $candidates */
        $candidates = $inbox->members()
            ->active()
            ->where('users.accepts_assignments', true)
            // A stable order is what makes the cursor mean anything. Ids never
            // change; names do, and a rename would silently rotate the team.
            ->orderBy('users.id')
            ->get();

        $cursor = $inbox->last_assigned_user_id;

        if ($cursor === null) {
            return $candidates;
        }

        // Everyone after the last person assigned, then everyone before them.
        // Expressed as "after this id" rather than an index so it still means
        // the right thing when that person has since left the inbox, or was
        // never in it.
        $after = $candidates->filter(fn (User $user) => $user->id > $cursor);

        return $after->concat($candidates->reject(fn (User $user) => $user->id > $cursor))->values();
    }

    /**
     * The candidate holding the fewest conversations that still need work.
     *
     * Counted across the whole tenant rather than within this inbox. An agent
     * is one person however many queues they are in, and counting per inbox
     * hands more work to someone precisely because they are already buried in
     * another one.
     *
     * Only the statuses that count as current work: resolved and closed are
     * not a load on anybody, and counting them would permanently penalise
     * whoever has been here longest. A snoozed conversation is not load
     * either, which is the whole reason it was snoozed.
     *
     * @param  Collection<int, User>  $rotation  in turn order, which is also
     *                                           the tie-break
     */
    private function leastBusy(Collection $rotation): User
    {
        $load = Conversation::query()
            ->whereIn('assignee_id', $rotation->pluck('id'))
            ->whereIn('status', ConversationStatus::needingAttention())
            ->notMerged()
            ->selectRaw('assignee_id, count(*) as total')
            ->groupBy('assignee_id')
            ->pluck('total', 'assignee_id');

        // PHP's sorts are stable as of 8.0, so an all-zero team — everyone's
        // first day, or a quiet morning — falls through to rotation order
        // instead of handing everything to the lowest id.
        return $rotation->sortBy(fn (User $user) => (int) $load->get($user->id, 0))->first();
    }
}
