<?php

namespace App\Tenancy;

use App\Models\BusinessHour;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Answers when a tenant is open.
 *
 * Every calculation happens in the tenant's own timezone, from an IANA
 * identifier rather than an offset. That distinction is the whole reason this
 * is a class and not two lines at a call site: an offset is correct until the
 * next daylight-saving transition and then quietly an hour wrong, in a
 * direction nobody notices until an SLA is measured against it.
 *
 * Stored times are local wall clock. A team that opens at nine opens at nine
 * all year — it is the UTC instant that moves across a DST boundary, not them,
 * and storing UTC would freeze one side of that into the data.
 */
class BusinessSchedule
{
    /** How far ahead nextOpeningAfter() will look before giving up. */
    private const SEARCH_DAYS = 14;

    /** @var Collection<int, BusinessHour>|null */
    private ?Collection $hours = null;

    /** Built per use rather than cached, so a schedule edited mid-request is seen. */
    public function __construct(private Tenant $tenant) {}

    /**
     * Whether the desk is open at a given instant.
     *
     * The instant is converted into the tenant's own timezone first, so the
     * answer follows their working day rather than the server's.
     *
     * @param  CarbonInterface  $at  any instant, in any timezone
     * @return bool true when it falls inside an interval, treating the closing
     *              time as exclusive
     */
    public function isOpenAt(CarbonInterface $at): bool
    {
        $local = CarbonImmutable::parse($at)->setTimezone($this->tenant->timezone);

        foreach ($this->intervalsAround($local) as [$opens, $closes]) {
            if ($local >= $opens && $local < $closes) {
                return true;
            }
        }

        return false;
    }

    /**
     * The next instant the tenant opens, or null if they never do.
     *
     * Returns the given moment itself when already open, so a caller asking
     * "when can this be worked on?" gets "now" rather than tomorrow morning.
     */
    public function nextOpeningAfter(CarbonInterface $at): ?CarbonImmutable
    {
        $local = CarbonImmutable::parse($at)->setTimezone($this->tenant->timezone);

        if ($this->isOpenAt($local)) {
            return $local;
        }

        $candidates = [];

        for ($day = 0; $day <= self::SEARCH_DAYS; $day++) {
            foreach ($this->intervalsOn($local->addDays($day)) as [$opens]) {
                if ($opens > $local) {
                    $candidates[] = $opens;
                }
            }
        }

        return $candidates === [] ? null : min($candidates);
    }

    /**
     * Intervals that could contain this moment: the ones starting today, plus
     * yesterday's that run past midnight.
     *
     * @return list<array{CarbonImmutable, CarbonImmutable}>
     */
    private function intervalsAround(CarbonImmutable $local): array
    {
        return [
            ...$this->intervalsOn($local->subDay()),
            ...$this->intervalsOn($local),
        ];
    }

    /**
     * Every interval beginning on this local date, as absolute instants.
     *
     * @return list<array{CarbonImmutable, CarbonImmutable}>
     */
    private function intervalsOn(CarbonImmutable $date): array
    {
        $intervals = [];

        foreach ($this->hours() as $hour) {
            if ($hour->day_of_week !== $date->dayOfWeek) {
                continue;
            }

            $opens = $this->at($date, $hour->opens_at);
            $closes = $this->at($date, $hour->closes_at);

            // A night shift closes on the following day, so its end instant
            // belongs to tomorrow rather than being earlier than its start.
            if ($hour->crossesMidnight()) {
                $closes = $closes->addDay();
            }

            $intervals[] = [$opens, $closes];
        }

        return $intervals;
    }

    /**
     * Pins an "HH:MM" wall-clock time onto a given local date.
     *
     * @param  string  $time  as stored, local to the tenant rather than UTC
     */
    private function at(CarbonImmutable $date, string $time): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return $date->setTime($hour, $minute);
    }

    /** @return Collection<int, BusinessHour> */
    private function hours(): Collection
    {
        // Loaded once per instance: a schedule is read repeatedly while
        // scanning forward for the next opening, and it cannot change in
        // between.
        //
        // Scoped by the tenant this schedule is *for*, through the named
        // escape hatch, rather than by whichever tenant happens to be current.
        // They are usually the same; when they aren't — a console command, a
        // job running for another tenant — the global scope would return no
        // rows, and no rows reads as "closed" rather than as an error.
        return $this->hours ??= BusinessHour::acrossAllTenants()
            ->where('tenant_id', $this->tenant->getKey())
            ->orderBy('day_of_week')
            ->orderBy('opens_at')
            ->get();
    }
}
