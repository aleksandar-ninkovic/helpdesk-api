<?php

namespace App\Http\Requests\CannedResponses;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCannedResponseRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Deferred to the controller: the check depends on whether the response is
     * being shared, which validation has not produced yet.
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
            'name' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:10000'],
            // Absent means personal. Asked for explicitly, so an agent cannot
            // publish to the whole tenant by leaving a field out.
            'shared' => ['sometimes', 'boolean'],
            'shortcode' => [
                'nullable', 'string', 'max:40', 'regex:/^[a-z0-9-]+$/',
                $this->uniqueWithinScope(),
            ],
        ];
    }

    /**
     * Shortcodes are unique among the responses one agent can see.
     *
     * Not a database constraint: MySQL treats NULLs in a unique index as
     * distinct, so a unique key over (tenant_id, user_id, shortcode) would
     * happily allow every shared response to share a shortcode — precisely
     * the case that matters.
     */
    private function uniqueWithinScope(): object
    {
        $shared = $this->boolean('shared');
        $userId = $shared ? null : $this->user()->getKey();

        return Rule::unique('canned_responses', 'shortcode')
            ->where(fn ($query) => $query
                ->where('tenant_id', $this->user()->tenant_id)
                ->when($userId === null, fn ($q) => $q->whereNull('user_id'))
                ->when($userId !== null, fn ($q) => $q->where('user_id', $userId)))
            // The route parameter is {cannedResponse}; asking for
            // 'canned_response' returns null, and ignoring null means the
            // record collides with itself the moment it is edited.
            ->ignore($this->route('cannedResponse')?->getKey());
    }

    /**
     * The one message worth writing by hand — the shortcode pattern, whose
     * default reads as a regex to the agent who tripped it.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'shortcode.regex' => __('helpdesk.validation.shortcode'),
        ];
    }

    /** @return array{shared: bool, attributes: array<string, mixed>} */
    public function payload(): array
    {
        return [
            'shared' => $this->boolean('shared'),
            'attributes' => [
                'name' => $this->string('name')->value(),
                'body' => $this->string('body')->value(),
                'shortcode' => $this->input('shortcode') ?: null,
                'user_id' => $this->boolean('shared') ? null : $this->user()->getKey(),
            ],
        ];
    }
}
