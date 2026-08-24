<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Http\Requests\UpdateTenantProfileRequest;
use App\Models\AuditLog;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

/**
 * How this tenant tells its customers to reach it.
 *
 * Separate from TenantController::show, which is public so the SPA can name
 * the workspace before anyone signs in, and which promises to expose nothing
 * beyond what the subdomain already gave away. These fields are readable by
 * staff and writable by admins — the same split business hours use, and for
 * the same reason: knowing the support number is not an administrative act,
 * changing it is.
 */
class TenantProfileController extends Controller
{
    /** The tenant's published contact details. Readable by any agent. */
    public function show(TenantContext $tenants): JsonResponse
    {
        return response()->json(['data' => $this->payload($tenants)]);
    }

    /**
     * Publishes new contact details, and records which fields moved.
     *
     * An edit that changes nothing writes no audit entry: a log full of no-ops
     * is a log nobody reads.
     */
    public function update(UpdateTenantProfileRequest $request, TenantContext $tenants): JsonResponse
    {
        $tenant = $tenants->currentOrFail();

        $this->authorize('administer', $tenant);

        $tenant->update($request->safe()->only([
            'legal_name', 'support_email', 'support_phone', 'website_url', 'address',
        ]));

        // Field names, not values. The tenant row still holds what they are;
        // what the log is for is who changed the company's published contact
        // details, and when.
        $changed = array_values(array_diff(array_keys($tenant->getChanges()), ['updated_at']));

        if ($changed !== []) {
            AuditLog::record(AuditAction::TenantProfileUpdated, $tenant, ['fields' => $changed]);
        }

        return response()->json(['data' => $this->payload($tenants)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(TenantContext $tenants): array
    {
        $tenant = $tenants->currentOrFail()->fresh();

        return [
            'name' => $tenant->name,
            'legal_name' => $tenant->legal_name,
            // Resolved here rather than in the browser, so every caller agrees
            // on what a customer should be shown.
            'public_name' => $tenant->publicName(),
            'support_email' => $tenant->support_email,
            'support_phone' => $tenant->support_phone,
            'website_url' => $tenant->website_url,
            'address' => $tenant->address,
        ];
    }
}
