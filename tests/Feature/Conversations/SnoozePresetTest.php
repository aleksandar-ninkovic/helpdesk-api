<?php

namespace Tests\Feature\Conversations;

use App\Enums\SnoozePreset;
use App\Models\BusinessHour;
use App\Models\Tenant;
use App\Tenancy\BusinessSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * What the snooze shortcuts actually mean.
 *
 * All of them resolve in the tenant's own timezone against their own working
 * hours, which is the reason they are resolved on the server: the browser
 * knows neither, and telling it both just to label a button would publish the
 * schedule to every agent's console for no gain.
 *
 * This is BusinessSchedule's first production consumer. Until now it was
 * exercised only by its own test, which is a thing worth not leaving true.
 */
class SnoozePresetTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    /** A tenant open 09:00-17:00 Monday to Friday, in Belgrade. */
    private function tenant(string $timezone = 'Europe/Belgrade'): Tenant
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme', 'timezone' => $timezone]);

        $this->asTenant($tenant, function () {
            foreach (range(1, 5) as $weekday) {
                BusinessHour::create([
                    'day_of_week' => $weekday,
                    'opens_at' => '09:00:00',
                    'closes_at' => '17:00:00',
                ]);
            }
        });

        return $tenant;
    }

    private function resolve(Tenant $tenant, SnoozePreset $preset, string $now): CarbonImmutable
    {
        return $preset->resolve(
            $tenant,
            new BusinessSchedule($tenant),
            CarbonImmutable::parse($now),
        )->setTimezone($tenant->timezone);
    }

    public function test_later_today_is_three_hours_on_and_ignores_the_schedule(): void
    {
        $tenant = $this->tenant();

        // 16:00 local on a Wednesday: three hours lands at 19:00, after close.
        // Deliberately not moved to the next opening. Somebody is clearly
        // working, because they just clicked it.
        $at = $this->resolve($tenant, SnoozePreset::LaterToday, '2026-09-02 14:00:00 UTC');

        $this->assertSame('2026-09-02 19:00', $at->format('Y-m-d H:i'));
    }

    public function test_tomorrow_means_the_next_morning_the_desk_opens(): void
    {
        $tenant = $this->tenant();

        // Wednesday afternoon, so tomorrow is Thursday at opening time rather
        // than midnight or a bare 24 hours later.
        $at = $this->resolve($tenant, SnoozePreset::Tomorrow, '2026-09-02 14:00:00 UTC');

        $this->assertSame('2026-09-03 09:00', $at->format('Y-m-d H:i'));
    }

    public function test_tomorrow_on_a_friday_skips_the_weekend(): void
    {
        $tenant = $this->tenant();

        // The case that makes this worth doing at all. A bare +1 day here
        // returns a conversation on Saturday morning, when nobody is reading,
        // and it sits at the top of the queue until Monday anyway.
        $at = $this->resolve($tenant, SnoozePreset::Tomorrow, '2026-09-04 14:00:00 UTC');

        $this->assertSame('2026-09-07 09:00', $at->format('Y-m-d H:i'));
        $this->assertSame('Monday', $at->format('l'));
    }

    public function test_next_week_is_the_coming_monday_even_when_asked_on_a_monday(): void
    {
        $tenant = $this->tenant();

        // Asked on Monday 7 September. "Next week" must move forward a week
        // rather than resolving to this morning, which is what startOfWeek
        // alone would do.
        $at = $this->resolve($tenant, SnoozePreset::NextWeek, '2026-09-07 08:00:00 UTC');

        $this->assertSame('2026-09-14 09:00', $at->format('Y-m-d H:i'));
        $this->assertSame('Monday', $at->format('l'));
    }

    public function test_a_tenant_with_no_business_hours_still_gets_a_sensible_morning(): void
    {
        // Business hours are optional, so this is an ordinary tenant rather
        // than a broken one. Falling back beats refusing to snooze.
        $tenant = Tenant::factory()->create(['slug' => 'globex', 'timezone' => 'Europe/Belgrade']);

        $at = $this->resolve($tenant, SnoozePreset::Tomorrow, '2026-09-02 14:00:00 UTC');

        $this->assertSame('2026-09-03 09:00', $at->format('Y-m-d H:i'));
    }

    public function test_the_tenants_timezone_decides_which_day_tomorrow_is(): void
    {
        // 23:00 UTC on the 2nd is already the 3rd in Auckland, so "tomorrow"
        // there is the 4th. Stored in UTC either way; the point is that the
        // day is chosen locally rather than from the server's clock.
        $tenant = Tenant::factory()->create(['slug' => 'kiwi', 'timezone' => 'Pacific/Auckland']);

        $at = $this->resolve($tenant, SnoozePreset::Tomorrow, '2026-09-02 23:00:00 UTC');

        $this->assertSame('2026-09-04 09:00', $at->format('Y-m-d H:i'));
    }
}
