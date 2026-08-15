<?php

namespace Tests\Feature\Tenancy;

use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class TenantResolutionTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_a_known_subdomain_resolves_to_its_tenant(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        $this->getJson('https://acme.'.$this->centralDomain().'/api/user');

        $this->assertTrue(app(TenantContext::class)->check());
        $this->assertSame($tenant->id, app(TenantContext::class)->id());
    }

    public function test_an_unknown_subdomain_is_not_found(): void
    {
        $this->getJson('https://nope.'.$this->centralDomain().'/api/user')
            ->assertNotFound();
    }

    public function test_the_central_domain_resolves_no_tenant(): void
    {
        Tenant::factory()->create(['slug' => 'acme']);

        $this->getJson($this->centralUrl('/api/user'));

        $this->assertFalse(app(TenantContext::class)->check());
    }

    public function test_nested_subdomains_are_not_treated_as_tenants(): void
    {
        Tenant::factory()->create(['slug' => 'acme']);

        // The wildcard TLS cert only covers one level, so a.b.domain should
        // never be accepted as tenant "a.b".
        $this->getJson('https://a.acme.'.$this->centralDomain().'/api/user')
            ->assertNotFound();
    }

    public function test_run_for_sets_and_restores_the_previous_tenant(): void
    {
        $context = app(TenantContext::class);
        $first = Tenant::factory()->create();
        $second = Tenant::factory()->create();

        $context->set($first);

        $returned = $context->runFor($second, function () use ($context, $second) {
            $this->assertSame($second->id, $context->id());

            return 'result';
        });

        $this->assertSame('result', $returned);
        $this->assertSame($first->id, $context->id(), 'previous tenant should be restored');
    }

    public function test_run_for_restores_the_previous_tenant_even_when_the_callback_throws(): void
    {
        $context = app(TenantContext::class);
        $first = Tenant::factory()->create();

        $context->set($first);

        try {
            $context->runFor(Tenant::factory()->create(), function () {
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame($first->id, $context->id());
    }

    public function test_models_are_stamped_with_the_current_tenant_on_create(): void
    {
        $tenant = Tenant::factory()->create();

        $user = app(TenantContext::class)->runFor(
            $tenant,
            fn () => User::factory()->create()
        );

        $this->assertSame($tenant->id, $user->tenant_id);
    }
}
