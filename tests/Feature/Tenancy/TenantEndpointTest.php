<?php

namespace Tests\Feature\Tenancy;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class TenantEndpointTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_it_returns_the_current_tenant_without_authentication(): void
    {
        Tenant::factory()->create(['slug' => 'acme', 'name' => 'Acme']);

        $this->getJson('https://acme.'.$this->centralDomain().'/api/tenant')
            ->assertOk()
            ->assertExactJson(['name' => 'Acme', 'slug' => 'acme']);
    }

    public function test_it_returns_no_content_on_the_central_domain(): void
    {
        $this->getJson($this->centralUrl('/api/tenant'))
            ->assertNoContent();
    }

    public function test_it_is_not_found_for_an_unknown_tenant(): void
    {
        $this->getJson('https://nope.'.$this->centralDomain().'/api/tenant')
            ->assertNotFound();
    }
}
