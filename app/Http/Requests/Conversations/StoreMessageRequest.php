<?php

namespace App\Http\Requests\Conversations;

use App\Enums\MessageVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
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
        ];
    }
}
