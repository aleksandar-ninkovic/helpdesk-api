<?php

namespace App\Http\Requests\Tags;

use App\Models\Tag;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTagRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Deferred to the controller, which checks 'create' or 'update' depending on
     * which action is running.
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
            'name' => [
                'required', 'string', 'max:60',
                // Compared in normalised form, or "Billing" would pass the
                // check and then collide with "billing" at the index — a 500
                // where a 422 belongs.
                Rule::unique('tags', 'name')
                    ->where('tenant_id', $this->user()->tenant_id)
                    ->ignore($this->route('tag')?->getKey()),
            ],
            'colour' => ['sometimes', 'string', 'max:20'],
        ];
    }

    /**
     * Normalises the name before the rules run, so the uniqueness check
     * compares what will actually be stored rather than what was typed.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('name')) {
            // Normalised before validation rather than after, so the
            // uniqueness rule above compares what will actually be stored.
            $this->merge(['name' => Tag::normalise((string) $this->input('name'))]);
        }
    }
}
