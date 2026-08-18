<?php

namespace App\Http\Controllers;

use App\Actions\RecordMessage;
use App\Attachments\AttachmentStore;
use App\Enums\MessageVisibility;
use App\Http\Requests\Conversations\StoreMessageRequest;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Http\UploadedFile;

class MessageController extends Controller
{
    /**
     * An agent's reply, or an internal note on the same thread.
     */
    public function store(
        StoreMessageRequest $request,
        Conversation $conversation,
        RecordMessage $record,
        AttachmentStore $attachments,
    ): MessageResource {
        $this->authorize('reply', $conversation);

        $files = $request->file('attachments', []);

        $message = $record(
            conversation: $conversation,
            author: $request->user(),
            body: $request->string('body')->value(),
            visibility: $request->enum('visibility', MessageVisibility::class)
                ?? MessageVisibility::Public,
            // Stored before MessageRecorded goes out, so the outbound reply is
            // built from a message that already has its files. Any failure
            // here fails the request rather than being swallowed: unlike
            // inbound mail, there is someone watching who can try again, and
            // silently sending a reply that promises an attachment it doesn't
            // carry is worse than an error.
            then: fn ($message) => $this->storeUploads($attachments, $message, $files),
        );

        return MessageResource::make($message->load(['author', 'attachments']));
    }

    /**
     * @param  array<int, UploadedFile>  $files
     */
    private function storeUploads(AttachmentStore $attachments, Message $message, array $files): void
    {
        foreach ($files as $file) {
            $attachments->store(
                message: $message,
                contents: (string) $file->get(),
                filename: (string) $file->getClientOriginalName(),
                mimeType: $file->getClientMimeType(),
            );
        }
    }
}
