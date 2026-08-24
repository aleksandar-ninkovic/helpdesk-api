<?php

namespace App\Http\Controllers;

use App\Http\Requests\Conversations\UpdateConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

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
            ->with(['inbox', 'contact', 'assignee', 'tags'])
            ->when($request->integer('inbox_id'), fn ($q, $id) => $q->where('inbox_id', $id))
            ->when($request->string('status')->value(), fn ($q, $s) => $q->where('status', $s))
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
     * is editable — the subject and its messages are the record.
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
}
