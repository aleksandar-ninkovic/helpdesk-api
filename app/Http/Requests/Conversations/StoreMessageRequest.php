<?php

namespace App\Http\Requests\Conversations;

use App\Enums\MessageVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMessageRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Deferred to the controller, which checks 'reply' against the conversation.
     */
    public function authorize(): bool
    {
        return true;
    }

    /** Laravel's file size rule counts kilobytes; the config is in bytes. */
    private function maxKilobytes(): int
    {
        return (int) floor(((int) config('attachments.max_bytes')) / 1024);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string'],
            // Omitted means a normal reply; internal notes have to be asked
            // for, so a client can't leak one outward by forgetting a field.
            'visibility' => ['sometimes', Rule::enum(MessageVisibility::class)],

            // Capped in count as well as size: ten files at the per-file limit
            // is already more than most mail providers will carry, and an
            // unbounded array is a cheap way to tie up a worker.
            'attachments' => ['sometimes', 'array', 'max:10'],
            // No type restriction. A help desk receives whatever customers
            // send, and agents answer in kind; blocking by extension mostly
            // stops legitimate files while anything hostile just gets renamed.
            // The protection that matters is at the other end — downloads are
            // forced to attachment disposition and never served as their own
            // type.
            'attachments.*' => ['file', 'max:'.$this->maxKilobytes()],
        ];
    }
}
