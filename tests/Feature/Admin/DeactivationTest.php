<?php

namespace Tests\Feature\Admin;

use App\Actions\RecordMessage;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class DeactivationTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['slug' => 'acme']);
    }

    private function deactivated(): User
    {
        return $this->asTenant($this->tenant, fn () => User::factory()->create([
            'password' => Hash::make('password123'),
            'deactivated_at' => now(),
        ]));
    }

    public function test_a_deactivated_user_cannot_sign_in(): void
    {
        $user = $this->deactivated();

        $this->fromTenantFrontend($this->tenant)
            ->postJson($this->urlFor($this->tenant, '/api/login'), [
                'email' => $user->email,
                'password' => 'password123',
            ])
            ->assertStatus(422);

        $this->assertGuest('web');
    }

    public function test_an_existing_session_stops_working_immediately(): void
    {
        $user = $this->asTenant($this->tenant, fn () => User::factory()->create());

        $this->actingAs($user)
            ->getJson($this->urlFor($this->tenant, '/api/user'))
            ->assertOk();

        $user->update(['deactivated_at' => now()]);
        Auth::forgetGuards();

        // Not "whenever their session expires" — an admin clicking deactivate
        // means now.
        $this->actingAs($user->fresh())
            ->getJson($this->urlFor($this->tenant, '/api/user'))
            ->assertForbidden();
    }

    public function test_deactivated_users_are_absent_from_the_assignee_list(): void
    {
        $admin = $this->asTenant($this->tenant, fn () => User::factory()->admin()->create());
        $this->deactivated();

        $this->actingAs($admin)
            ->getJson($this->urlFor($this->tenant, '/api/users'))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_the_admin_screen_can_ask_for_them(): void
    {
        $admin = $this->asTenant($this->tenant, fn () => User::factory()->admin()->create());
        $this->deactivated();

        $this->actingAs($admin)
            ->getJson($this->urlFor($this->tenant, '/api/users?include_deactivated=1'))
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_they_keep_their_name_on_messages_they_wrote(): void
    {
        $admin = $this->asTenant($this->tenant, fn () => User::factory()->admin()->create());

        $author = $this->asTenant($this->tenant, fn () => User::factory()->create(['name' => 'Departed Colleague']));
        $conversation = $this->asTenant($this->tenant, fn () => Conversation::factory()->create());

        $this->asTenant($this->tenant, function () use ($conversation, $author) {
            app(RecordMessage::class)($conversation, $author, 'I looked into this.');
        });

        $author->update(['deactivated_at' => now()]);

        // The whole reason deactivation exists rather than deletion: the
        // thread is the record, and it must not quietly lose an author.
        $this->actingAs($admin)
            ->getJson($this->urlFor($this->tenant, "/api/conversations/{$conversation->id}"))
            ->assertOk()
            ->assertJsonFragment(['name' => 'Departed Colleague']);
    }

    public function test_reactivating_restores_access(): void
    {
        $owner = $this->asTenant($this->tenant, fn () => User::factory()->owner()->create());
        $user = $this->deactivated();

        $this->actingAs($owner)
            ->postJson($this->urlFor($this->tenant, "/api/users/{$user->id}/reactivate"))
            ->assertOk();

        $this->assertNull($user->fresh()->deactivated_at);
    }
}
