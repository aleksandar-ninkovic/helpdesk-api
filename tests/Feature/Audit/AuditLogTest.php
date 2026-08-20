<?php

namespace Tests\Feature\Audit;

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\CannedResponse;
use App\Models\Inbox;
use App\Models\Invitation;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The audit log exists because it cannot be backfilled: every privileged action
 * taken before it shipped is gone. These cover the properties that make it
 * worth keeping — it records who, it survives the thing it describes, it does
 * not cross tenants, and it holds nothing about a person.
 */
class AuditLogTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_an_entry_records_the_actor_the_subject_and_the_tenant(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$admin, $agent] = $this->asTenant($acme, fn () => [
            User::factory()->admin()->create(),
            User::factory()->create(),
        ]);

        $this->actingAs($admin);
        $this->asTenant($acme, fn () => AuditLog::record(
            AuditAction::UserDeactivated,
            $agent,
        ));

        // Re-read rather than assert on what record() returned: the question is
        // what landed in the table, not what we handed it.
        $entry = AuditLog::acrossAllTenants()->sole();

        $this->assertSame($acme->id, $entry->tenant_id);
        $this->assertSame(AuditAction::UserDeactivated, $entry->action);
        $this->assertSame($admin->id, $entry->actor_id);
        $this->assertSame('user', $entry->actor_type);
        $this->assertSame($agent->id, $entry->subject_id);
        $this->assertSame('user', $entry->subject_type);
    }

    public function test_the_actor_is_null_when_the_system_acts_alone(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $agent = $this->asTenant($acme, fn () => User::factory()->create());

        // Nobody is authenticated, but the flag is what makes that deliberate
        // rather than an accident of context.
        $this->asTenant($acme, fn () => AuditLog::record(
            AuditAction::UserDeactivated,
            $agent,
            system: true,
        ));

        $this->assertNull(AuditLog::acrossAllTenants()->sole()->actor_id);
    }

    public function test_changing_a_role_records_what_it_changed_from(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$owner, $agent] = $this->asTenant($acme, fn () => [
            User::factory()->owner()->create(),
            User::factory()->create(['role' => UserRole::Agent]),
        ]);

        $this->actingAs($owner)
            ->patchJson($this->urlFor($acme, "/api/users/{$agent->id}"), [
                'role' => UserRole::Admin->value,
            ])
            ->assertOk();

        $entry = AuditLog::acrossAllTenants()->sole();

        // The old role is the half the row itself can no longer answer, which
        // is the whole reason this entry is worth writing.
        $this->assertSame(AuditAction::UserRoleChanged, $entry->action);
        $this->assertSame(UserRole::Agent->value, $entry->meta['from']);
        $this->assertSame(UserRole::Admin->value, $entry->meta['to']);
    }

    public function test_revoking_an_invitation_outlives_the_invitation(): void
    {
        Notification::fake();

        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$admin, $invitation] = $this->asTenant($acme, fn () => [
            User::factory()->admin()->create(),
            Invitation::factory()->create(),
        ]);

        $this->actingAs($admin)
            ->deleteJson($this->urlFor($acme, "/api/invitations/{$invitation->id}"))
            ->assertNoContent();

        $entry = AuditLog::acrossAllTenants()
            ->where('action', AuditAction::InvitationRevoked)
            ->sole();

        // The invitation is gone; the entry still points at where it was. That
        // is the point — a revoked invitation leaves nothing behind but this.
        $this->assertSame($invitation->id, $entry->subject_id);
        $this->assertDatabaseMissing('invitations', ['id' => $invitation->id]);
    }

    public function test_inbox_membership_changes_are_recorded_both_ways(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$admin, $inbox, $joining, $leaving] = $this->asTenant($acme, fn () => [
            User::factory()->admin()->create(),
            Inbox::factory()->create(),
            User::factory()->create(),
            User::factory()->create(),
        ]);

        $this->asTenant($acme, fn () => $inbox->members()->sync([$leaving->id]));

        $this->actingAs($admin)
            ->patchJson($this->urlFor($acme, "/api/inboxes/{$inbox->id}"), [
                'member_ids' => [$joining->id],
            ])
            ->assertOk();

        $entry = AuditLog::acrossAllTenants()
            ->where('action', AuditAction::InboxUpdated)
            ->sole();

        // Inbox membership is access control, so this is the audit question
        // most likely to be asked of an inbox edit.
        $this->assertSame([$joining->id], $entry->meta['members_attached']);
        $this->assertSame([$leaving->id], $entry->meta['members_detached']);
    }

    public function test_merging_tags_records_the_one_that_was_absorbed(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        // Named explicitly: tags are unique per tenant and the factory draws
        // from a small pool, so two unnamed ones collide often enough to be a
        // flake rather than a failure.
        [$admin, $loser, $winner] = $this->asTenant($acme, fn () => [
            User::factory()->admin()->create(),
            Tag::factory()->create(['name' => 'refund-request']),
            Tag::factory()->create(['name' => 'refund']),
        ]);

        $this->actingAs($admin)
            ->postJson($this->urlFor($acme, "/api/tags/{$loser->id}/merge"), [
                'into' => $winner->id,
            ])
            ->assertOk();

        $entry = AuditLog::acrossAllTenants()
            ->where('action', AuditAction::TagMerged)
            ->sole();

        // Subject is the survivor, because that is the tag someone is looking
        // at when they wonder where the other one went.
        $this->assertSame($winner->id, $entry->subject_id);
        $this->assertSame($loser->id, $entry->meta['merged_id']);
    }

    public function test_promoting_a_canned_response_records_whose_it_was(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$admin, $author] = $this->asTenant($acme, fn () => [
            User::factory()->admin()->create(),
            User::factory()->create(),
        ]);
        $response = $this->asTenant(
            $acme,
            fn () => CannedResponse::factory()->create(['user_id' => $author->id])
        );

        $this->actingAs($admin)
            ->postJson($this->urlFor($acme, "/api/canned-responses/{$response->id}/promote"))
            ->assertOk();

        $entry = AuditLog::acrossAllTenants()
            ->where('action', AuditAction::CannedResponsePromoted)
            ->sole();

        // Once promoted the row's user_id is null, so who wrote it is only
        // answerable from here.
        $this->assertSame($author->id, $entry->meta['promoted_from']);
    }

    public function test_one_tenants_audit_log_is_not_visible_to_another(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $agent = $this->asTenant($acme, fn () => User::factory()->create());

        $this->asTenant($acme, fn () => AuditLog::record(AuditAction::UserDeactivated, $agent));

        $this->assertSame(0, $this->asTenant($globex, fn () => AuditLog::count()));
        $this->assertSame(1, $this->asTenant($acme, fn () => AuditLog::count()));
    }

    public function test_the_table_holds_no_personal_data(): void
    {
        // Structural rather than a matter of discipline. meta is the one column
        // through which a name or an address could reach a table that must
        // never hold either, which is why what goes in it is decided at each
        // call site rather than forwarded wholesale.
        $columns = array_map(
            fn ($c) => $c->Field,
            DB::select('SHOW COLUMNS FROM audit_logs')
        );

        sort($columns);

        $this->assertSame(
            [
                'action', 'actor_id', 'actor_type', 'created_at', 'id', 'meta',
                'subject_id', 'subject_type', 'tenant_id',
            ],
            $columns,
            'a new column here needs deliberate thought about erasure'
        );
    }

    public function test_nothing_records_an_email_address(): void
    {
        Notification::fake();

        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $admin = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        $this->actingAs($admin)
            ->postJson($this->urlFor($acme, '/api/invitations'), [
                'email' => 'someone@example.test',
                'role' => UserRole::Agent->value,
            ])
            ->assertCreated();

        // Inviting someone is the action most tempted to store an address,
        // since the address is the entire input. It records the role instead.
        $entry = AuditLog::acrossAllTenants()
            ->where('action', AuditAction::InvitationIssued)
            ->sole();

        $this->assertStringNotContainsString(
            'someone@example.test',
            json_encode($entry->getAttributes()) ?: '',
        );
        $this->assertSame(UserRole::Agent->value, $entry->meta['role']);
    }

    public function test_entries_have_no_updated_at_to_revise(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $agent = $this->asTenant($acme, fn () => User::factory()->create());

        $entry = $this->asTenant(
            $acme,
            fn () => AuditLog::record(AuditAction::UserDeactivated, $agent)
        );

        // An append-only table something can quietly edit is just a table.
        $this->assertNull($entry::UPDATED_AT);
        $this->assertArrayNotHasKey('updated_at', $entry->getAttributes());
    }
}
