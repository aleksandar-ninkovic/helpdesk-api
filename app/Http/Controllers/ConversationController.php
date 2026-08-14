<?php

namespace App\Http\Controllers;

use App\Enums\ConversationStatus;
use App\Http\Requests\Conversations\StoreConversationRequest;
use App\Http\Requests\Conversations\UpdateConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class ConversationController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $conversations = Conversation::query()
            ->visibleTo($request->user())
            ->with(['inbox', 'contact', 'assignee'])
            ->when($request->integer('inbox_id'), fn ($q, $id) => $q->where('inbox_id', $id))
            ->when($request->string('status')->value(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->integer('assignee_id'), fn ($q, $id) => $q->where('assignee_id', $id))
            ->latest('last_message_at')
            ->paginate(25);

        return ConversationResource::collection($conversations);
    }

    public function show(Request $request, Conversation $conversation): ConversationResource
    {
        $this->authorize('view', $conversation);

        $conversation->load([
            'inbox',
            'contact',
            'assignee',
            'messages' => fn ($q) => $q->with('author')->oldest(),
        ]);

        return ConversationResource::make($conversation);
    }

    /**
     * Simulates an inbound message. Real ingestion will do the same three
     * writes, differing only in where the contact and body come from.
     */
    public function store(StoreConversationRequest $request): ConversationResource
    {
        $inbox = Inbox::findOrFail($request->integer('inbox_id'));

        $this->authorize('createIn', [Conversation::class, $inbox]);

        $conversation = DB::transaction(function () use ($request, $inbox) {
            $contact = Contact::firstOrCreate(
                ['email' => $request->string('contact_email')->value()],
                ['name' => $request->string('contact_name')->value() ?: null],
            );

            $conversation = Conversation::create([
                'inbox_id' => $inbox->id,
                'contact_id' => $contact->id,
                'subject' => $request->string('subject')->value() ?: null,
                'status' => ConversationStatus::Open,
            ]);

            // Authored by the contact: this is inbound, not an agent reply.
            $message = Message::make(['body_text' => $request->string('body')->value()]);
            $message->conversation()->associate($conversation);
            $message->author()->associate($contact);
            $message->save();

            return $conversation;
        });

        return ConversationResource::make(
            $conversation->load(['inbox', 'contact', 'messages.author'])
        );
    }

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
