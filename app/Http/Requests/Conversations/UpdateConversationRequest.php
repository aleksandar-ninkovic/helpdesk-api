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
            // Every status except Snoozed, which is not something a client
            // may simply assert. It carries a wake time, and a conversation
            // left Snoozed with a null snoozed_until leaves the queue and
            // never comes back: the scheduler only ever looks at rows that
            // are due. Snoozing goes through its own endpoint, which is the
            // only place that sets both columns together.
            'status' => [
                'sometimes',
                Rule::enum(ConversationStatus::class)
                    ->except(ConversationStatus::Snoozed),
            ],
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
