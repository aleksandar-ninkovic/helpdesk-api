<?php

namespace App\Http\Requests\Users;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Deferred to the controller: the check depends on the role being assigned as
     * well as the target, which validation has not produced yet.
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
            // Owner is excluded: a tenant has exactly one, set when it was
            // provisioned. Moving it is a transfer, a different operation.
            'role' => [
                'required',
                Rule::enum(UserRole::class)->only(
                    array_filter(UserRole::cases(), fn (UserRole $r) => $r->isInvitable())
                ),
            ],
        ];
    }
}
