<?php

namespace App\Http\Requests\Users;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Someone editing their own details. Not role, not deactivation — those are
 * administrative acts against a person, and live on UpdateUserRequest behind
 * the authority rule.
 */
class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The route resolves the subject from the session, so there is no
        // other person's profile this request could be aimed at.
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            // Loose on purpose. Numbers are written differently everywhere,
            // and this one is dialled by a colleague rather than parsed by
            // anything, so a strict pattern would only reject valid input.
            'phone' => ['nullable', 'string', 'max:32'],
        ];
    }
}
