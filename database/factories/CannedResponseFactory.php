<?php

namespace Database\Factories;

use App\Models\CannedResponse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CannedResponse>
 */
class CannedResponseFactory extends Factory
{
    protected $model = CannedResponse::class;

    public function definition(): array
    {
        return [
            'user_id' => null,
            'name' => 'Refund policy',
            'shortcode' => 'refund',
            'body' => 'Hi {{contact.first_name}}, refunds take five working days.',
        ];
    }

    /** Owned by one agent rather than shared with the tenant. */
    public function ownedBy(int $userId): static
    {
        return $this->state(fn () => ['user_id' => $userId]);
    }
}
