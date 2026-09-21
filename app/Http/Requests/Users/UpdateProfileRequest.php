<?php

namespace App\Http\Requests\Users;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Someone editing their own details. Not role, not deactivation: those are
 * administrative acts against a person, and live on UpdateUserRequest behind
 * the authority rule.
 */
class UpdateProfileRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Always: the route resolves the subject from the session, so there is no
     * other person's profile this could be aimed at.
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
            'name' => ['required', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            // Loose on purpose. Numbers are written differently everywhere,
            // and this one is dialled by a colleague rather than parsed by
            // anything, so a strict pattern would only reject valid input.
            'phone' => ['nullable', 'string', 'max:32'],
            // Both preferences rather than facts about the person, and both
            // only ever set by their owner. An admin deciding who gets emailed
            // or who is available for work would be a different feature with a
            // different screen behind the authority rule.
            'email_notifications' => ['sometimes', 'boolean'],
            'accepts_assignments' => ['sometimes', 'boolean'],
        ];
    }
}
