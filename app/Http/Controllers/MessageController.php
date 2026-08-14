<?php

namespace App\Http\Controllers;

use App\Enums\MessageVisibility;
use App\Http\Requests\Conversations\StoreMessageRequest;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use App\Models\Message;

class MessageController extends Controller
{
    /**
     * An agent's reply, or an internal note on the same thread.
     */
    public function store(StoreMessageRequest $request, Conversation $conversation): MessageResource
    {
        $this->authorize('reply', $conversation);

        $message = Message::make([
            'body_text' => $request->string('body')->value(),
            'visibility' => $request->enum('visibility', MessageVisibility::class)
                ?? MessageVisibility::Public,
        ]);

        $message->conversation()->associate($conversation);
        $message->author()->associate($request->user());
        $message->save();

        return MessageResource::make($message->load('author'));
    }
}
