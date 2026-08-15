<?php

namespace Tests\Feature\Conversations;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class UserListTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_an_agent_can_list_colleagues_to_assign_to(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        [$agent] = $this->asTenant($tenant, fn () => [
            User::factory()->create(['name' => 'Agent One']),
            User::factory()->create(['name' => 'Agent Two']),
        ]);

        $this->actingAs($agent)
            ->getJson($this->urlFor($tenant, '/api/users'))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Agent One');
    }

    public function test_another_tenants_users_are_not_listed(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $agent = $this->asTenant($acme, fn () => User::factory()->create());
        $this->asTenant($globex, fn () => User::factory()->count(3)->create());

        $this->actingAs($agent)
            ->getJson($this->urlFor($acme, '/api/users'))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_guests_cannot_list_users(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        $this->getJson($this->urlFor($tenant, '/api/users'))
            ->assertUnauthorized();
    }
}
