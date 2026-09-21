<?php

namespace Tests\Feature\Admin;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Editing your own details, and the name parts the templates draw on.
 *
 * The interesting cases are the missing ones: a person who never filled these
 * in, and a person with one name. Both are ordinary, and both have to produce
 * something a signature can use.
 */
class ProfileTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_someone_can_edit_their_own_details(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $agent = $this->asTenant($acme, fn () => User::factory()->create(['name' => 'Ada L']));

        $this->actingAs($agent)
            ->patchJson($this->urlFor($acme, '/api/profile'), [
                'name' => 'Ada Lovelace',
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'phone' => '+381 60 123 4567',
            ])
            ->assertOk();

        $agent->refresh();

        $this->assertSame('Ada Lovelace', $agent->name);
        $this->assertSame('Ada', $agent->first_name);
        $this->assertSame('+381 60 123 4567', $agent->phone);
    }

    public function test_the_profile_route_cannot_be_aimed_at_someone_else(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$agent, $colleague] = $this->asTenant($acme, fn () => [
            User::factory()->create(),
            User::factory()->create(['name' => 'Untouched']),
        ]);

        // There is no {user} in the path, so the only thing an id in the body
        // can do is be ignored. Asserted rather than assumed, because "the
        // route has no parameter" is exactly the kind of protection that
        // quietly stops being true when someone adds one.
        $this->actingAs($agent)
            ->patchJson($this->urlFor($acme, '/api/profile'), [
                'id' => $colleague->id,
                'name' => 'Renamed',
            ])
            ->assertOk();

        $this->assertSame('Untouched', $colleague->fresh()->name);
        $this->assertSame('Renamed', $agent->fresh()->name);
    }

    public function test_editing_a_profile_cannot_change_a_role(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $agent = $this->asTenant($acme, fn () => User::factory()->create());

        // Role is an administrative act against a person and goes through the
        // authority rule. Reaching it through the self-service endpoint would
        // be a straight privilege escalation.
        $this->actingAs($agent)
            ->patchJson($this->urlFor($acme, '/api/profile'), [
                'name' => 'Ada',
                'role' => 'owner',
            ])
            ->assertOk();

        $this->assertSame('agent', $agent->fresh()->role->value);
    }

    public function test_name_parts_fall_back_to_splitting_the_display_name(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $agent = $this->asTenant(
            $acme,
            fn () => User::factory()->create(['name' => 'Ada Lovelace'])
        );

        // Nobody filled the columns in, which is every user the migration
        // touched and every one created since without them.
        $this->assertNull($agent->first_name);
        $this->assertSame('Ada', $agent->firstName());
        $this->assertSame('Lovelace', $agent->lastName());
    }

    public function test_a_person_with_one_name_has_no_surname(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $agent = $this->asTenant($acme, fn () => User::factory()->create(['name' => 'Prince']));

        // Not an error state. A signature reading ",  Prince" is correct, and
        // one reading ",  Prince Prince" is what naive splitting produces.
        $this->assertSame('Prince', $agent->firstName());
        $this->assertSame('', $agent->lastName());
    }

    public function test_the_columns_win_over_the_split_when_they_are_filled(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $agent = $this->asTenant($acme, fn () => User::factory()->create([
            'name' => 'Aleksandar Ninkovic',
            'first_name' => 'Alex',
        ]));

        // The whole reason the columns exist: the guess is wrong for anyone
        // who goes by something other than the front of their legal name.
        $this->assertSame('Alex', $agent->firstName());
        $this->assertSame('Ninkovic', $agent->lastName());
    }

    public function test_the_two_preferences_on_this_screen_actually_persist(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $agent = $this->asTenant($acme, fn () => User::factory()->create());

        // Read back from the database rather than off the model the factory
        // just built. Both defaults are database-level, and a database-level
        // default is not on the in-memory instance until it is refreshed: the
        // same trap that once recorded a null channel in the audit log.
        $agent->refresh();

        // Both default the way the product decided: email off, available for
        // work on.
        $this->assertFalse($agent->email_notifications);
        $this->assertTrue($agent->accepts_assignments);

        $this->actingAs($agent)
            ->patchJson($this->urlFor($acme, '/api/profile'), [
                'name' => $agent->name,
                'email_notifications' => true,
                'accepts_assignments' => false,
            ])
            ->assertOk();

        $agent->refresh();

        // Written as its own test because the email toggle spent a while
        // shipped and inert: the screen sent the key, the request rules did
        // not list it, so safe()->only dropped it and the response still said
        // "Saved". A preference that silently does not save is worse than one
        // that is missing, because nobody goes looking for it.
        $this->assertTrue($agent->email_notifications);
        $this->assertFalse($agent->accepts_assignments);
    }

    public function test_a_colleagues_phone_is_visible_to_staff(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$agent, $colleague] = $this->asTenant($acme, fn () => [
            User::factory()->create(),
            User::factory()->create(['phone' => '+381 60 123 4567']),
        ]);

        $response = $this->actingAs($agent)
            ->getJson($this->urlFor($acme, '/api/users'))
            ->assertOk();

        // It exists so staff can reach each other, so staff can see it. What
        // it must never reach is a customer, which is enforced by its absence
        // from the renderer's token list: see CannedResponseRendererTest.
        $this->assertStringContainsString('+381 60 123 4567', $response->getContent() ?: '');
    }
}
