<?php

namespace Tests\Feature\Tenancy;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_returns_the_current_tenant_without_authentication(): void
    {
        Tenant::factory()->create(['slug' => 'acme', 'name' => 'Acme']);

        $this->getJson('https://acme.laravel12.test/api/tenant')
            ->assertOk()
            ->assertExactJson(['name' => 'Acme', 'slug' => 'acme']);
    }

    public function test_it_returns_no_content_on_the_central_domain(): void
    {
        $this->getJson('https://laravel12.test/api/tenant')
            ->assertNoContent();
    }

    public function test_it_is_not_found_for_an_unknown_tenant(): void
    {
        $this->getJson('https://nope.laravel12.test/api/tenant')
            ->assertNotFound();
    }
}
