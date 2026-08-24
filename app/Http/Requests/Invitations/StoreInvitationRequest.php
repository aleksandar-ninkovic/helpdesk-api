<?php

namespace App\Http\Requests\Invitations;

use App\Enums\UserRole;
use App\Models\Invitation;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreInvitationRequest extends FormRequest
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
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'role' => [
                'required',
                // Owner is excluded: a tenant has exactly one, created when
                // the tenant is provisioned, and transferring it is a
                // different operation from inviting a colleague.
                Rule::enum(UserRole::class)->only(
                    array_filter(UserRole::cases(), fn (UserRole $r) => $r->isInvitable())
                ),
            ],
        ];
    }

    /**
     * Adds the two checks that need a query rather than a rule: that the
     * address does not already hold an account here, and that it does not
     * already have an invitation pending.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $tenantId = app(TenantContext::class)->id();
            $email = $this->string('email')->value();

            // Both checks run outside TenantScope because they're raw
            // queries, so each constrains tenant_id explicitly.
            $alreadyMember = User::query()
                ->withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('email', $email)
                ->exists();

            if ($alreadyMember) {
                $validator->errors()->add('email', 'That person already has an account here.');

                return;
            }

            $alreadyInvited = Invitation::query()
                ->withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('email', $email)
                ->pending()
                ->exists();

            if ($alreadyInvited) {
                $validator->errors()->add('email', 'That person already has a pending invitation.');
            }
        });
    }
}
