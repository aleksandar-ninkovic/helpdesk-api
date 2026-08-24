<?php

namespace App\Http\Requests\BusinessHours;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBusinessHoursRequest extends FormRequest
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
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            // Checked against the system's own list rather than a pattern. An
            // identifier that merely looks plausible would be stored and then
            // silently treated as UTC, which is the failure this column exists
            // to prevent.
            'timezone' => ['required', 'string', Rule::in(timezone_identifiers_list())],

            // 'present' rather than 'required': an empty array is a tenant who
            // is never open, which is a legitimate thing to save.
            'hours' => ['present', 'array', 'max:50'],
            'hours.*.day_of_week' => ['required', 'integer', 'between:0,6'],
            'hours.*.opens_at' => ['required', 'date_format:H:i'],
            'hours.*.closes_at' => ['required', 'date_format:H:i'],
        ];
    }
}
