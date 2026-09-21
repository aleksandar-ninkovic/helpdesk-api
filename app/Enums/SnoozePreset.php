<?php

namespace App\Enums;

use App\Models\Tenant;
use App\Tenancy\BusinessSchedule;
use Carbon\CarbonImmutable;

/**
 * The shortcuts offered instead of making someone pick a date and time.
 *
 * Every one of these resolves against the tenant's own timezone and working
 * hours, which is the point: "tomorrow" means tomorrow morning where the team
 * is, not 00:00 UTC, and a conversation snoozed on Friday afternoon should
 * come back Monday rather than on Saturday when nobody is reading.
 *
 * This is the first production consumer of BusinessSchedule, which until now
 * was exercised only by its own test.
 */
enum SnoozePreset: string
{
    /** Out of the way for the rest of the morning, back this afternoon. */
    case LaterToday = 'later_today';

    /** The next working day, at whatever time the desk opens. */
    case Tomorrow = 'tomorrow';

    /** The start of the coming week, on the first day actually worked. */
    case NextWeek = 'next_week';

    /** How far "later today" pushes something. */
    private const LATER_TODAY_HOURS = 3;

    /**
     * The hour used when a tenant has no business hours configured at all.
     *
     * A real fallback rather than an error: business hours are optional, and
     * a tenant who never set them should still be able to snooze. Nine in
     * their own local morning is the least surprising answer.
     */
    private const FALLBACK_HOUR = 9;

    /**
     * Turns the shortcut into an instant.
     *
     * @param  ?CarbonImmutable  $now  injectable so the tests are not written
     *                                 against whatever time they happen to run
     * @return CarbonImmutable in UTC, ready to be stored
     */
    public function resolve(Tenant $tenant, BusinessSchedule $schedule, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $local = ($now ?? CarbonImmutable::now())->setTimezone($tenant->timezone);

        // Deliberately does not consult the schedule. "Later today" means a
        // few hours from now even on a day the desk is technically closed,
        // because someone is clearly working: they just clicked it.
        if ($this === self::LaterToday) {
            return $local->addHours(self::LATER_TODAY_HOURS)->utc();
        }

        $from = $this === self::NextWeek
            // startOfWeek is Monday by default, and `next` guarantees it moves
            // forward: asking on a Monday must not resolve to this morning.
            ? $local->addWeek()->startOfWeek()->startOfDay()
            : $local->addDay()->startOfDay();

        // Midnight is never inside a working interval, so this returns the
        // first opening on or after that day rather than the day itself.
        $opening = $schedule->nextOpeningAfter($from);

        return ($opening ?? $from->setTime(self::FALLBACK_HOUR, 0))->utc();
    }
}
