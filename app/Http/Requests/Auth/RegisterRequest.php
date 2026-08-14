<?php

namespace App\Http\Requests\Auth;

use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'string', 'email', 'max:255',
                // Emails are unique per tenant, not globally, so the same
                // person can hold an account in more than one tenant. The
                // tenant_id has to be matched explicitly here: the unique
                // rule builds its own query and so bypasses TenantScope.
                Rule::unique('users', 'email')->where(
                    'tenant_id',
                    app(TenantContext::class)->id()
                ),
            ],
            'password' => ['required', 'confirmed', Password::defaults()],
        ];
    }
}
