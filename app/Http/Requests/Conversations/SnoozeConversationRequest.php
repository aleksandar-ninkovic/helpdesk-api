<?php

namespace App\Http\Requests\Conversations;

use App\Enums\SnoozePreset;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Snoozing takes either a shortcut or an explicit instant, never both.
 *
 * Two fields rather than one because they are answered by different things:
 * a preset is resolved on the server against the tenant's working hours,
 * where an explicit time comes from a picker and is already an instant. A
 * client that sent a preset *and* a time would be asking two questions.
 */
class SnoozeConversationRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Deferred to the controller, which checks 'update' against the
     * conversation: the same access as changing its status by hand, which is
     * effectively what this is.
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
            'preset' => [
                'required_without:until',
                'prohibits:until',
                Rule::enum(SnoozePreset::class),
            ],
            // `after:now` rather than `after:today`: a time earlier today has
            // already passed, and storing it would produce a conversation that
            // leaves the queue and comes straight back on the next tick.
            'until' => ['required_without:preset', 'date', 'after:now'],
        ];
    }
}
