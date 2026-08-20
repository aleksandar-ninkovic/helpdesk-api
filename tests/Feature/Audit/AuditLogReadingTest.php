<?php

namespace Tests\Feature\Audit;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Reading the log. The write side is covered in AuditLogTest; this is about who
 * is allowed to look, and whether what they get back is usable.
 */
class AuditLogReadingTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_an_admin_can_read_the_tenants_audit_log(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$admin, $agent] = $this->asTenant($acme, fn () => [
            User::factory()->admin()->create(['name' => 'Ada']),
            User::factory()->create(),
        ]);

        $this->actingAs($admin);
        $this->asTenant($acme, fn () => AuditLog::record(AuditAction::UserDeactivated, $agent));

        $response = $this->actingAs($admin)
            ->getJson($this->urlFor($acme, '/api/audit-log'))
            ->assertOk();

        $response->assertJsonPath('data.0.action', AuditAction::UserDeactivated->value);
        $response->assertJsonPath('data.0.subject_id', $agent->id);

        // Resolved from the live user row rather than stored on the entry, so
        // erasing someone takes their name out of every entry at once.
        $response->assertJsonPath('data.0.actor.name', 'Ada');
    }

    public function test_an_agent_may_not_read_the_audit_log(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $agent = $this->asTenant($acme, fn () => User::factory()->create());

        // The log holds administrators to account; it is not a feed for the
        // team, and an agent reading it would learn things about colleagues
        // that no part of their job needs.
        $this->actingAs($agent)
            ->getJson($this->urlFor($acme, '/api/audit-log'))
            ->assertForbidden();
    }

    public function test_the_log_can_be_filtered_to_one_subject(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$admin, $agent, $inbox] = $this->asTenant($acme, fn () => [
            User::factory()->admin()->create(),
            User::factory()->create(),
            Inbox::factory()->create(),
        ]);

        $this->actingAs($admin);
        $this->asTenant($acme, function () use ($agent, $inbox) {
            AuditLog::record(AuditAction::UserDeactivated, $agent);
            AuditLog::record(AuditAction::InboxDeleted, $inbox);
        });

        // "What happened to this person" is one of the two questions the log
        // is actually asked.
        $response = $this->actingAs($admin)
            ->getJson($this->urlFor($acme, "/api/audit-log?subject_type=user&subject_id={$agent->id}"))
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.action', AuditAction::UserDeactivated->value);
    }

    public function test_the_log_can_be_filtered_to_one_action(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$admin, $agent, $inbox] = $this->asTenant($acme, fn () => [
            User::factory()->admin()->create(),
            User::factory()->create(),
            Inbox::factory()->create(),
        ]);

        $this->actingAs($admin);
        $this->asTenant($acme, function () use ($agent, $inbox) {
            AuditLog::record(AuditAction::UserDeactivated, $agent);
            AuditLog::record(AuditAction::InboxDeleted, $inbox);
        });

        $response = $this->actingAs($admin)
            ->getJson($this->urlFor($acme, '/api/audit-log?action=inbox.deleted'))
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.subject_id', $inbox->id);
    }

    public function test_an_admin_cannot_read_another_tenants_audit_log(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $globexAgent = $this->asTenant($globex, fn () => User::factory()->create());
        $this->asTenant($globex, fn () => AuditLog::record(
            AuditAction::UserDeactivated,
            $globexAgent,
            system: true,
        ));

        $acmeAdmin = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        $response = $this->actingAs($acmeAdmin)
            ->getJson($this->urlFor($acme, '/api/audit-log'))
            ->assertOk();

        // Not "an empty log is fine" — globex wrote an entry, and acme's admin
        // must not be able to see that it exists.
        $response->assertJsonCount(0, 'data');
        $this->assertSame(1, AuditLog::acrossAllTenants()->count());
    }

    public function test_the_response_carries_no_personal_data_beyond_the_actors_name(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$admin, $agent] = $this->asTenant($acme, fn () => [
            User::factory()->admin()->create(['name' => 'Ada']),
            User::factory()->create(['email' => 'secret@example.test']),
        ]);

        $this->actingAs($admin);
        $this->asTenant($acme, fn () => AuditLog::record(AuditAction::UserDeactivated, $agent));

        $response = $this->actingAs($admin)
            ->getJson($this->urlFor($acme, '/api/audit-log'))
            ->assertOk();

        // The subject is an id. Rendering the subject's address here would put
        // personal data back into the one view built to avoid holding it.
        $this->assertStringNotContainsString('secret@example.test', $response->getContent() ?: '');
    }
}
