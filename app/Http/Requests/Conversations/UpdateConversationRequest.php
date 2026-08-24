<?php

namespace App\Http\Requests\Conversations;

use App\Enums\ConversationPriority;
use App\Enums\ConversationStatus;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateConversationRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Deferred to the controller, which checks 'update' against the conversation.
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
            'status' => ['sometimes', Rule::enum(ConversationStatus::class)],
            'priority' => ['sometimes', Rule::enum(ConversationPriority::class)],
            // Nullable because unassigning is a normal action. Scoped for the
            // same reason as inbox_id in StoreConversationRequest.
            'assignee_id' => [
                'sometimes',
                'nullable',
                Rule::exists('users', 'id')->where(
                    'tenant_id',
                    app(TenantContext::class)->id()
                ),
            ],
        ];
    }
}
