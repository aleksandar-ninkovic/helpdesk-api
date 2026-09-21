<?php

namespace App\Http\Controllers;

use App\Actions\MergeConversations;
use App\Actions\SnoozeConversation;
use App\Actions\WakeConversation;
use App\Enums\ConversationStatus;
use App\Enums\SnoozePreset;
use App\Http\Requests\Conversations\MergeConversationRequest;
use App\Http\Requests\Conversations\SnoozeConversationRequest;
use App\Http\Requests\Conversations\UpdateConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Models\Conversation;
use App\Tenancy\BusinessSchedule;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use LogicException;

class ConversationController extends Controller
{
    /**
     * The conversations this agent may see, newest activity first.
     *
     * Narrowed by scopeVisibleTo rather than by a policy: which conversations
     * exist for you is a filtering question, and a policy would have to be
     * asked per row. Optional inbox, status and assignee filters come from the
     * query string.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $conversations = Conversation::query()
            ->visibleTo($request->user())
            // Tombstones left by a merge hold no messages any more; listing
            // them would be listing empty threads.
            ->notMerged()
            ->with(['inbox', 'contact', 'assignee', 'tags'])
            ->when($request->integer('inbox_id'), fn ($q, $id) => $q->where('inbox_id', $id))
            ->when($request->string('status')->value(), fn ($q, $s) => $q->where('status', $s))
            // Snoozed threads are hidden unless asked for by name, which is
            // the entire point of snoozing: a reminder that still sits in the
            // list has not got out of the way of anything. Asking for
            // status=snoozed is how someone reviews what they put down, so
            // this narrows the default rather than hiding them outright.
            ->unless(
                $request->string('status')->value() === ConversationStatus::Snoozed->value,
                fn ($q) => $q->where('status', '!=', ConversationStatus::Snoozed)
            )
            ->when($request->integer('assignee_id'), fn ($q, $id) => $q->where('assignee_id', $id))
            ->latest('last_message_at')
            ->paginate(25);

        return ConversationResource::collection($conversations);
    }

    /** One conversation with its full message thread, oldest first. */
    public function show(Request $request, Conversation $conversation): ConversationResource
    {
        $this->authorize('view', $conversation);

        $conversation->load([
            'inbox',
            'contact',
            'assignee',
            'tags',
            'messages' => fn ($q) => $q->with(['author', 'attachments'])->oldest(),
        ]);

        return ConversationResource::make($conversation);
    }

    /**
     * Changes status, priority or assignee. Nothing else about a conversation
     * is editable: the subject and its messages are the record.
     */
    public function update(UpdateConversationRequest $request, Conversation $conversation): ConversationResource
    {
        $this->authorize('update', $conversation);

        $conversation->fill($request->safe()->only(['status', 'priority', 'assignee_id']));
        $conversation->save();

        return ConversationResource::make(
            $conversation->load(['inbox', 'contact', 'assignee'])
        );
    }

    /**
     * Puts a conversation down until a time, and takes it out of the queue.
     *
     * Either a preset, resolved here against the tenant's own timezone and
     * working hours, or an explicit instant from a picker. The resolving
     * happens on the server because the browser does not know the tenant's
     * hours and should not be told them just to label a button.
     */
    public function snooze(
        SnoozeConversationRequest $request,
        Conversation $conversation,
        SnoozeConversation $snooze,
    ): ConversationResource {
        $this->authorize('update', $conversation);

        $tenant = app(TenantContext::class)->currentOrFail();

        $until = $request->filled('preset')
            ? $request->enum('preset', SnoozePreset::class)
                ->resolve($tenant, new BusinessSchedule($tenant))
            : CarbonImmutable::parse($request->date('until'));

        // A preset can land in the past only if the tenant's hours put it
        // there, which the action refuses. Translated to a 422 rather than a
        // 500: it is a configuration problem the caller can be told about.
        try {
            $snooze($conversation, $until, $request->user());
        } catch (LogicException $e) {
            abort(422, $e->getMessage());
        }

        return ConversationResource::make(
            $conversation->load(['inbox', 'contact', 'assignee'])
        );
    }

    /**
     * Brings a snoozed conversation back now, by hand.
     *
     * No notification: the person who asked for it is looking at it.
     */
    public function wake(
        Request $request,
        Conversation $conversation,
        WakeConversation $wake,
    ): ConversationResource {
        $this->authorize('update', $conversation);

        $wake($conversation, notify: false);

        return ConversationResource::make(
            $conversation->load(['inbox', 'contact', 'assignee'])
        );
    }

    /**
     * Folds this conversation into another, and returns the survivor.
     *
     * Authorized against both: merging moves messages out of one thread and
     * into another, so being allowed to touch only one of them is not enough.
     *
     * @return ConversationResource the winner, with the loser's messages
     */
    public function merge(
        MergeConversationRequest $request,
        Conversation $conversation,
        MergeConversations $merge,
    ): ConversationResource {
        $winner = Conversation::findOrFail($request->integer('into'));

        $this->authorize('update', $conversation);
        $this->authorize('update', $winner);

        // Merging into a tombstone is a reasonable thing for a client to ask:
        // the id may have come from a stale list, and resolving it is
        // kinder than refusing.
        $winner = $winner->resolveMerged();

        abort_if($winner->is($conversation), 422, 'A conversation cannot be merged into itself.');

        $merged = $merge($conversation, $winner);

        return ConversationResource::make(
            $merged->load(['inbox', 'contact', 'assignee', 'tags'])
        );
    }

    /**
     * Other conversations this contact has open, so an agent can see that a
     * new thread is probably a continuation of an existing one.
     *
     * The signal that makes merge discoverable without making it automatic.
     *
     * @return AnonymousResourceCollection at most five, newest first
     */
    public function siblings(Request $request, Conversation $conversation): AnonymousResourceCollection
    {
        $this->authorize('view', $conversation);

        $others = Conversation::query()
            ->visibleTo($request->user())
            ->notMerged()
            ->where('contact_id', $conversation->contact_id)
            ->whereKeyNot($conversation->getKey())
            ->whereIn('status', [ConversationStatus::Open, ConversationStatus::Pending])
            ->with(['inbox', 'assignee'])
            ->latest('last_message_at')
            ->limit(5)
            ->get();

        return ConversationResource::collection($others);
    }
}
