<?php

namespace App\Http\Requests\Conversations;

use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Stands in for inbound mail until ingestion exists: creates the contact,
 * the conversation, and its first message in one go.
 */
class StoreConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Deferred to the controller, which needs the resolved Inbox to ask
        // ConversationPolicy::createIn().
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'inbox_id' => [
                'required',
                // Scoped explicitly: the exists rule builds its own query and
                // so runs outside TenantScope, which would otherwise let a
                // caller name another tenant's inbox by id.
                Rule::exists('inboxes', 'id')->where(
                    'tenant_id',
                    app(TenantContext::class)->id()
                ),
            ],
            'contact_email' => ['required', 'string', 'email', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string'],
        ];
    }
}
