<?php

namespace Database\Factories;

use App\Enums\Channel;
use App\Models\Inbox;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Inbox>
 */
class InboxFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->word();

        return [
            'name' => ucfirst($name),
            'channel' => Channel::Email,
            'address' => $name.'@'.fake()->unique()->domainName(),
        ];
    }
}
