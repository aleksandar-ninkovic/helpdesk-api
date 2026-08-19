<?php

namespace App\Http\Requests\Tags;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MergeTagRequest extends FormRequest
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
            'into' => [
                'required', 'integer',
                // Scoped to the tenant here as well as by the global scope on
                // the lookup: this is the one operation that deletes, and an
                // id from elsewhere should be a validation failure rather than
                // a 404 halfway through.
                Rule::exists('tags', 'id')->where('tenant_id', $this->user()->tenant_id),
                'different:tag',
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        // Lets the 'different' rule above compare against the route's tag.
        $this->merge(['tag' => $this->route('tag')?->getKey()]);
    }
}
