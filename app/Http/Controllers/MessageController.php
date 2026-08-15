<?php

namespace App\Http\Controllers;

use App\Actions\RecordMessage;
use App\Enums\MessageVisibility;
use App\Http\Requests\Conversations\StoreMessageRequest;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;

class MessageController extends Controller
{
    /**
     * An agent's reply, or an internal note on the same thread.
     */
    public function store(
        StoreMessageRequest $request,
        Conversation $conversation,
        RecordMessage $record,
    ): MessageResource {
        $this->authorize('reply', $conversation);

        $message = $record(
            conversation: $conversation,
            author: $request->user(),
            body: $request->string('body')->value(),
            visibility: $request->enum('visibility', MessageVisibility::class)
                ?? MessageVisibility::Public,
        );

        return MessageResource::make($message->load('author'));
    }
}
