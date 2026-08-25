<?php

namespace App\Http\Requests\Conversations;

use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MergeConversationRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Deferred to the controller, which checks 'update' against *both*
     * conversations — the winner is only known after validation.
     */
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
            'into' => [
                'required',
                'integer',
                // Scoped explicitly: exists() builds its own query and so runs
                // outside TenantScope, which would otherwise let one tenant
                // name another\'s conversation and get a 404 halfway through
                // rather than a validation error.
                Rule::exists('conversations', 'id')
                    ->where('tenant_id', app(TenantContext::class)->id()),
                'different:conversation',
            ],
        ];
    }

    /**
     * Copies the route\'s conversation id into the input, so the 'different'
     * rule can refuse merging a conversation into itself.
     */
    protected function prepareForValidation(): void
    {
        $this->merge(['conversation' => $this->route('conversation')?->getKey()]);
    }
}
