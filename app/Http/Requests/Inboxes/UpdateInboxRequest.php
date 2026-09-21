<?php

namespace App\Http\Requests\Inboxes;

use App\Enums\AssignmentStrategy;
use App\Enums\Channel;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInboxRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Deferred to the controller, which checks 'update' against the inbox.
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
        $tenantId = app(TenantContext::class)->id();

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'address' => [
                'sometimes', 'string', 'email', 'max:255',
                // Scoped explicitly: unique builds its own query and so runs
                // outside TenantScope, which would otherwise make one tenant's
                // address collide with another's.
                Rule::unique('inboxes', 'address')
                    ->where('tenant_id', $tenantId)
                    ->ignore($this->route('inbox')),
            ],
            'channel' => ['sometimes', Rule::enum(Channel::class)],
            'assignment_strategy' => ['sometimes', Rule::enum(AssignmentStrategy::class)],
            // Nullable so an admin can clear it. Length is generous: a
            // signature holds an address block, and the tokens expand.
            'signature' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'member_ids' => ['sometimes', 'array'],
            'member_ids.*' => [
                Rule::exists('users', 'id')->where('tenant_id', $tenantId),
            ],
        ];
    }
}
