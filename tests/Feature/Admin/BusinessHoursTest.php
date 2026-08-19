<?php

namespace Tests\Feature\Admin;

use App\Models\BusinessHour;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class BusinessHoursTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = Tenant::factory()->create(['slug' => 'acme', 'timezone' => 'UTC']);
    }

    private function admin(): User
    {
        return $this->asTenant($this->acme, fn () => User::factory()->admin()->create());
    }

    /** @return array<string, mixed> */
    private function schedule(array $hours = [], string $timezone = 'Europe/Belgrade'): array
    {
        return ['timezone' => $timezone, 'hours' => $hours];
    }

    public function test_an_admin_sets_the_timezone_and_hours(): void
    {
        $response = $this->actingAs($this->admin())
            ->putJson($this->urlFor($this->acme, '/api/business-hours'), $this->schedule([
                ['day_of_week' => 1, 'opens_at' => '09:00', 'closes_at' => '17:00'],
                ['day_of_week' => 2, 'opens_at' => '09:00', 'closes_at' => '17:00'],
            ]))
            ->assertOk();

        $response->assertJsonPath('data.timezone', 'Europe/Belgrade');
        $response->assertJsonCount(2, 'data.hours');
        // Returned as HH:MM, not with the seconds the column stores.
        $response->assertJsonPath('data.hours.0.opens_at', '09:00');

        $this->assertSame('Europe/Belgrade', $this->acme->fresh()->timezone);
    }

    public function test_saving_replaces_the_previous_schedule(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->putJson($this->urlFor($this->acme, '/api/business-hours'), $this->schedule([
            ['day_of_week' => 1, 'opens_at' => '09:00', 'closes_at' => '17:00'],
            ['day_of_week' => 6, 'opens_at' => '10:00', 'closes_at' => '14:00'],
        ]))->assertOk();

        // A week is edited as a week: dropping Saturday means it is gone, not
        // that it was left out of a patch.
        $this->actingAs($admin)->putJson($this->urlFor($this->acme, '/api/business-hours'), $this->schedule([
            ['day_of_week' => 1, 'opens_at' => '08:00', 'closes_at' => '16:00'],
        ]))->assertOk()->assertJsonCount(1, 'data.hours');

        $this->assertSame(1, $this->asTenant($this->acme, fn () => BusinessHour::count()));
    }

    public function test_an_empty_schedule_is_allowed(): void
    {
        $this->actingAs($this->admin())
            ->putJson($this->urlFor($this->acme, '/api/business-hours'), $this->schedule([]))
            ->assertOk()
            ->assertJsonPath('data.open_now', false)
            ->assertJsonPath('data.next_opening_at', null);
    }

    public function test_an_unknown_timezone_is_rejected(): void
    {
        $this->actingAs($this->admin())
            ->putJson($this->urlFor($this->acme, '/api/business-hours'), $this->schedule([], 'Europe/Nowhere'))
            ->assertStatus(422);

        // Rejected rather than stored and silently treated as UTC, which is
        // the failure this column exists to prevent.
        $this->assertSame('UTC', $this->acme->fresh()->timezone);
    }

    public function test_a_malformed_time_is_rejected(): void
    {
        $this->actingAs($this->admin())
            ->putJson($this->urlFor($this->acme, '/api/business-hours'), $this->schedule([
                ['day_of_week' => 1, 'opens_at' => '9am', 'closes_at' => '17:00'],
            ]))
            ->assertStatus(422);
    }

    public function test_an_agent_may_read_the_hours(): void
    {
        $agent = $this->asTenant($this->acme, fn () => User::factory()->create());

        // Knowing whether the desk is open is not an administrative question.
        $this->actingAs($agent)
            ->getJson($this->urlFor($this->acme, '/api/business-hours'))
            ->assertOk()
            ->assertJsonPath('data.timezone', 'UTC');
    }

    public function test_an_agent_may_not_change_them(): void
    {
        $agent = $this->asTenant($this->acme, fn () => User::factory()->create());

        $this->actingAs($agent)
            ->putJson($this->urlFor($this->acme, '/api/business-hours'), $this->schedule([]))
            ->assertForbidden();
    }

    public function test_another_tenants_schedule_is_untouched(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex', 'timezone' => 'UTC']);

        $this->asTenant($globex, fn () => BusinessHour::factory()->create([
            'day_of_week' => 3,
            'opens_at' => '09:00:00',
            'closes_at' => '17:00:00',
        ]));

        // The replace deletes before inserting, so a scope failure here would
        // wipe another tenant's week rather than merely leaking a read.
        $this->actingAs($this->admin())
            ->putJson($this->urlFor($this->acme, '/api/business-hours'), $this->schedule([
                ['day_of_week' => 1, 'opens_at' => '09:00', 'closes_at' => '17:00'],
            ]))
            ->assertOk();

        $this->assertSame(1, $this->asTenant($globex, fn () => BusinessHour::count()));
        $this->assertSame('UTC', $globex->fresh()->timezone);
    }
}
