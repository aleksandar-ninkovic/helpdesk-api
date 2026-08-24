<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Http\Requests\BusinessHours\UpdateBusinessHoursRequest;
use App\Models\AuditLog;
use App\Models\BusinessHour;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class BusinessHoursController extends Controller
{
    /**
     * The tenant's working week, plus whether they are open right now.
     *
     * Readable by any agent: knowing whether the desk is open is not an
     * administrative question. "Open now" is answered here rather than in the
     * browser, because the client's clock and timezone are its own.
     */
    public function show(TenantContext $tenants): JsonResponse
    {
        return response()->json(['data' => $this->payload($tenants)]);
    }

    /**
     * Replaces the whole schedule rather than patching intervals.
     *
     * A working week is edited as a week: someone moves Friday's closing time
     * and drops Saturday in one go. Diffing that into per-row updates would
     * buy nothing and lose the guarantee that what is stored is exactly what
     * was submitted.
     */
    public function update(UpdateBusinessHoursRequest $request, TenantContext $tenants): JsonResponse
    {
        $tenant = $tenants->currentOrFail();

        $this->authorize('administer', $tenant);

        DB::transaction(function () use ($request, $tenant) {
            $tenant->update(['timezone' => $request->string('timezone')->value()]);

            // Delete then insert, in a transaction, so a failure part way
            // through cannot leave a tenant open at hours nobody chose.
            BusinessHour::query()->delete();

            foreach ($request->array('hours') as $interval) {
                BusinessHour::create([
                    'day_of_week' => (int) $interval['day_of_week'],
                    'opens_at' => $interval['opens_at'].':00',
                    'closes_at' => $interval['closes_at'].':00',
                ]);
            }
        });

        // Recorded after the transaction commits, so a rolled-back edit leaves
        // no entry claiming it happened. The subject is the tenant, because the
        // schedule is a tenant setting rather than a row anyone points at.
        AuditLog::record(AuditAction::BusinessHoursUpdated, $tenant, [
            'timezone' => $tenant->timezone,
            'intervals' => count($request->array('hours')),
        ]);

        return response()->json(['data' => $this->payload($tenants)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(TenantContext $tenants): array
    {
        $tenant = $tenants->currentOrFail()->fresh();

        return [
            'timezone' => $tenant->timezone,
            'hours' => BusinessHour::query()
                ->orderBy('day_of_week')
                ->orderBy('opens_at')
                ->get()
                ->map(fn (BusinessHour $hour) => [
                    'day_of_week' => $hour->day_of_week,
                    // Trimmed to HH:MM. Seconds are noise nobody sets, and
                    // returning them would make the client strip them back off.
                    'opens_at' => substr((string) $hour->opens_at, 0, 5),
                    'closes_at' => substr((string) $hour->closes_at, 0, 5),
                ])
                ->values(),
            // Answered here rather than in the browser: the client's clock and
            // its timezone are its own, and neither is the tenant's.
            'open_now' => $tenant->schedule()->isOpenAt(now()),
            'next_opening_at' => $tenant->schedule()->nextOpeningAfter(now()),
        ];
    }
}
