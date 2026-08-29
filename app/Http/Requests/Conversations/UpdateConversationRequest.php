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
            // Nullable because unassigning is a normal action, and scoped
            // explicitly: exists() builds its own query and so runs outside
            // TenantScope, which would otherwise let one tenant assign a
            // conversation to another tenant's agent.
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
