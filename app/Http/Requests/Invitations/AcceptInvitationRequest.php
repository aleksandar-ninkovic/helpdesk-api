<?php

namespace App\Http\Requests\Invitations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class AcceptInvitationRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Open by definition: the recipient has no account yet, and the token in the
     * URL is the credential.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The email isn't accepted from the client — it comes from the
     * invitation, so accepting can't be redirected to another address.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ];
    }
}
