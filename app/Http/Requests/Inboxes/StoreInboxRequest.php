<?php

namespace App\Http\Requests\Inboxes;

use App\Enums\AssignmentStrategy;
use App\Enums\Channel;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInboxRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Deferred to the controller, which checks 'create' against the policy.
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
            'name' => ['required', 'string', 'max:255'],
            'address' => [
                'required', 'string', 'email', 'max:255',
                // Scoped explicitly: unique builds its own query and so runs
                // outside TenantScope, which would otherwise make one tenant's
                // address collide with another's.
                Rule::unique('inboxes', 'address')->where('tenant_id', $tenantId),
            ],
            'signature' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'channel' => ['sometimes', Rule::enum(Channel::class)],
            'assignment_strategy' => ['sometimes', Rule::enum(AssignmentStrategy::class)],
            'member_ids' => ['sometimes', 'array'],
            'member_ids.*' => [
                Rule::exists('users', 'id')->where('tenant_id', $tenantId),
            ],
        ];
    }
}
