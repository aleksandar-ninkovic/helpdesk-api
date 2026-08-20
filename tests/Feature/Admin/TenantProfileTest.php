<?php

namespace Tests\Feature\Admin;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The tenant's own contact details — the ones meant to reach customers.
 *
 * Organisational rather than personal, which is what separates them from
 * users.phone: these are published on purpose, and a signature is where they
 * are published to.
 */
class TenantProfileTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_an_admin_can_publish_the_companys_contact_details(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $admin = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        $this->actingAs($admin)
            ->putJson($this->urlFor($acme, '/api/tenant/profile'), [
                'legal_name' => 'Acme Support Ltd',
                'support_email' => 'help@acme.test',
                'support_phone' => '+381 11 555 0100',
                'website_url' => 'https://acme.test',
                'address' => "12 Example Street\nBelgrade",
            ])
            ->assertOk()
            ->assertJsonPath('data.public_name', 'Acme Support Ltd')
            ->assertJsonPath('data.support_phone', '+381 11 555 0100');
    }

    public function test_the_public_name_falls_back_to_the_workspace_name(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme', 'name' => 'Acme']);
        $agent = $this->asTenant($acme, fn () => User::factory()->create());

        // Most tenants will never set a legal name, and "Acme" at the foot of
        // an email is fine. The column is for the ones where it is not.
        $this->actingAs($agent)
            ->getJson($this->urlFor($acme, '/api/tenant/profile'))
            ->assertOk()
            ->assertJsonPath('data.public_name', 'Acme')
            ->assertJsonPath('data.legal_name', null);
    }

    public function test_any_agent_may_read_the_details_but_not_change_them(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $agent = $this->asTenant($acme, fn () => User::factory()->create());

        // Knowing the company's support number is not an administrative act;
        // publishing a different one is. Same split as business hours.
        $this->actingAs($agent)
            ->getJson($this->urlFor($acme, '/api/tenant/profile'))
            ->assertOk();

        $this->actingAs($agent)
            ->putJson($this->urlFor($acme, '/api/tenant/profile'), ['support_phone' => '+1 555 0100'])
            ->assertForbidden();
    }

    public function test_publishing_contact_details_is_audited_by_field(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $admin = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        $this->actingAs($admin)
            ->putJson($this->urlFor($acme, '/api/tenant/profile'), [
                'support_phone' => '+381 11 555 0100',
            ])
            ->assertOk();

        $entry = AuditLog::acrossAllTenants()
            ->where('action', AuditAction::TenantProfileUpdated)
            ->sole();

        // Names, not values: the row still holds what they are. What the log
        // answers is who changed the company's published details.
        $this->assertSame(['support_phone'], $entry->meta['fields']);
        $this->assertSame($acme->id, $entry->subject_id);
    }

    public function test_a_change_that_changes_nothing_is_not_recorded(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme', 'support_phone' => '+381 11 555 0100']);
        $admin = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        $this->actingAs($admin)
            ->putJson($this->urlFor($acme, '/api/tenant/profile'), [
                'support_phone' => '+381 11 555 0100',
            ])
            ->assertOk();

        // A log full of "changed nothing" is a log nobody reads.
        $this->assertSame(0, AuditLog::acrossAllTenants()->count());
    }

    public function test_a_website_without_a_scheme_is_refused(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $admin = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        // Rendered into a signature as a link. "acme.test" without a scheme
        // resolves relative to whatever the reader's client guesses.
        $this->actingAs($admin)
            ->putJson($this->urlFor($acme, '/api/tenant/profile'), ['website_url' => 'acme.test'])
            ->assertStatus(422);
    }

    public function test_the_public_tenant_endpoint_still_gives_away_nothing_extra(): void
    {
        $acme = Tenant::factory()->create([
            'slug' => 'acme',
            'support_phone' => '+381 11 555 0100',
            'address' => '12 Example Street',
        ]);

        // GET /api/tenant is unauthenticated, so the SPA can name the
        // workspace on the login screen. It promised to expose nothing beyond
        // what the subdomain already told you, and adding columns to the
        // tenant must not quietly change that.
        $response = $this->getJson($this->urlFor($acme, '/api/tenant'))->assertOk();

        $this->assertSame(['name', 'slug'], array_keys($response->json()));
    }
}
