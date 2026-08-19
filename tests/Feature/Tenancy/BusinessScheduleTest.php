<?php

namespace Tests\Feature\Tenancy;

use App\Models\BusinessHour;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class BusinessScheduleTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    /** @param list<array{int, string, string}> $intervals */
    private function tenantOpen(string $timezone, array $intervals): Tenant
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme', 'timezone' => $timezone]);

        $this->asTenant($tenant, function () use ($intervals) {
            foreach ($intervals as [$day, $opens, $closes]) {
                BusinessHour::factory()->create([
                    'day_of_week' => $day,
                    'opens_at' => $opens,
                    'closes_at' => $closes,
                ]);
            }
        });

        return $tenant;
    }

    /** Weekdays 09:00–17:00 in Belgrade. */
    private function officeHours(string $timezone = 'Europe/Belgrade'): Tenant
    {
        return $this->tenantOpen($timezone, [
            [1, '09:00:00', '17:00:00'],
            [2, '09:00:00', '17:00:00'],
            [3, '09:00:00', '17:00:00'],
            [4, '09:00:00', '17:00:00'],
            [5, '09:00:00', '17:00:00'],
        ]);
    }

    public function test_it_is_open_during_the_working_day(): void
    {
        $tenant = $this->officeHours();

        // Wednesday 10:00 local.
        $this->assertTrue($tenant->schedule()->isOpenAt(
            CarbonImmutable::parse('2026-08-19 10:00', 'Europe/Belgrade')
        ));
    }

    public function test_it_is_closed_before_opening_and_after_closing(): void
    {
        $tenant = $this->officeHours();
        $schedule = $tenant->schedule();

        $this->assertFalse($schedule->isOpenAt(CarbonImmutable::parse('2026-08-19 08:59', 'Europe/Belgrade')));
        // Closing time is the end of the interval, not still inside it.
        $this->assertFalse($schedule->isOpenAt(CarbonImmutable::parse('2026-08-19 17:00', 'Europe/Belgrade')));
    }

    public function test_a_day_with_no_hours_is_closed(): void
    {
        $tenant = $this->officeHours();

        // Sunday. Closed is the absence of rows rather than a value meaning
        // "not open", so there is nothing to get wrong here.
        $this->assertFalse($tenant->schedule()->isOpenAt(
            CarbonImmutable::parse('2026-08-23 12:00', 'Europe/Belgrade')
        ));
    }

    public function test_the_question_is_answered_in_the_tenants_timezone(): void
    {
        $tenant = $this->officeHours();

        // 07:30 UTC is 09:30 in Belgrade in August — open there, and the
        // middle of the night in UTC terms. Anything comparing wall clocks
        // without converting gets this wrong.
        $this->assertTrue($tenant->schedule()->isOpenAt(
            CarbonImmutable::parse('2026-08-19 07:30', 'UTC')
        ));

        $this->assertFalse($tenant->schedule()->isOpenAt(
            CarbonImmutable::parse('2026-08-19 16:00', 'UTC')
        ));
    }

    public function test_opening_time_survives_a_daylight_saving_change(): void
    {
        $tenant = $this->officeHours();
        $schedule = $tenant->schedule();

        // Europe/Belgrade is UTC+2 in summer and UTC+1 in winter. A team that
        // opens at nine opens at nine on both sides of the transition; it is
        // the UTC instant that moves. Storing an offset, or storing UTC, gets
        // one of these two wrong.
        // Summer, UTC+2: 07:30 UTC is 09:30 local and open, 06:30 UTC is
        // 08:30 local and not.
        $this->assertTrue($schedule->isOpenAt(CarbonImmutable::parse('2026-10-20 07:30', 'UTC')));
        $this->assertFalse($schedule->isOpenAt(CarbonImmutable::parse('2026-10-20 06:30', 'UTC')));

        // Winter, UTC+1: the same two local times are now an hour later in
        // UTC. Both assertions above would flip if the offset were stored.
        $this->assertTrue($schedule->isOpenAt(CarbonImmutable::parse('2026-11-03 08:30', 'UTC')));
        $this->assertFalse($schedule->isOpenAt(CarbonImmutable::parse('2026-11-03 07:30', 'UTC')));
    }

    public function test_a_split_shift_is_two_intervals_with_a_gap(): void
    {
        // Monday, closed over lunch.
        $tenant = $this->tenantOpen('Europe/Belgrade', [
            [1, '09:00:00', '13:00:00'],
            [1, '14:00:00', '18:00:00'],
        ]);

        $schedule = $tenant->schedule();

        $this->assertTrue($schedule->isOpenAt(CarbonImmutable::parse('2026-08-17 12:00', 'Europe/Belgrade')));
        $this->assertFalse($schedule->isOpenAt(CarbonImmutable::parse('2026-08-17 13:30', 'Europe/Belgrade')));
        $this->assertTrue($schedule->isOpenAt(CarbonImmutable::parse('2026-08-17 15:00', 'Europe/Belgrade')));
    }

    public function test_a_shift_running_past_midnight_stays_open(): void
    {
        // Monday 22:00 until 02:00 on Tuesday.
        $tenant = $this->tenantOpen('Europe/Belgrade', [[1, '22:00:00', '02:00:00']]);
        $schedule = $tenant->schedule();

        $this->assertTrue($schedule->isOpenAt(CarbonImmutable::parse('2026-08-17 23:00', 'Europe/Belgrade')));
        // Tuesday, small hours — still inside Monday's interval.
        $this->assertTrue($schedule->isOpenAt(CarbonImmutable::parse('2026-08-18 01:00', 'Europe/Belgrade')));
        $this->assertFalse($schedule->isOpenAt(CarbonImmutable::parse('2026-08-18 03:00', 'Europe/Belgrade')));
    }

    public function test_the_next_opening_is_now_when_already_open(): void
    {
        $tenant = $this->officeHours();
        $at = CarbonImmutable::parse('2026-08-19 10:00', 'Europe/Belgrade');

        // A caller asking "when can this be worked on?" while open wants
        // "now", not tomorrow morning.
        $this->assertTrue($at->equalTo($tenant->schedule()->nextOpeningAfter($at)));
    }

    public function test_the_next_opening_skips_the_weekend(): void
    {
        $tenant = $this->officeHours();

        // Friday evening.
        $next = $tenant->schedule()->nextOpeningAfter(
            CarbonImmutable::parse('2026-08-21 18:00', 'Europe/Belgrade')
        );

        $this->assertSame('2026-08-24 09:00', $next->format('Y-m-d H:i'));
    }

    public function test_a_tenant_that_is_never_open_has_no_next_opening(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'globex', 'timezone' => 'UTC']);

        // Null rather than a date far in the future, so a caller has to decide
        // what that means instead of quietly scheduling something for never.
        $this->assertNull($tenant->schedule()->nextOpeningAfter(CarbonImmutable::now()));
    }

    public function test_the_schedule_is_read_for_its_own_tenant_not_the_current_one(): void
    {
        $acme = $this->officeHours();
        $globex = Tenant::factory()->create(['slug' => 'globex', 'timezone' => 'Europe/Belgrade']);

        // Asked about acme while globex is the resolved tenant. The scope
        // would return no rows, and no rows reads as "closed" — a wrong answer
        // rather than an error.
        $open = $this->asTenant($globex, fn () => $acme->schedule()->isOpenAt(
            CarbonImmutable::parse('2026-08-19 10:00', 'Europe/Belgrade')
        ));

        $this->assertTrue($open);
    }
}
