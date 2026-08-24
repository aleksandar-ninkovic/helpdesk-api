<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTenantProfileRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Deferred to the controller, which holds the resolved tenant and checks
     * 'administer' against it.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Everything is optional and nullable: a tenant that has published no
     * phone number is an ordinary state, and clearing one has to be possible.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'legal_name' => ['nullable', 'string', 'max:255'],
            'support_email' => ['nullable', 'email', 'max:255'],
            // Loose, like the staff number: phone formats differ everywhere and
            // this is dialled by a person, not parsed by anything.
            'support_phone' => ['nullable', 'string', 'max:32'],
            // Scheme required, so a signature never renders a link that only
            // works when the reader guesses at it.
            'website_url' => ['nullable', 'url', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
