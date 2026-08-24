<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\StoreTenantRequest;
use App\Models\Invitation;
use App\Models\Tenant;
use App\Notifications\InvitationIssued;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Platform staff onboarding a new tenant. Central-domain routes: no tenant is
 * resolved here, which is exactly why the owner invitation has to be created
 * inside TenantContext::runFor() below.
 */
class TenantProvisioningController extends Controller
{
    /** Every tenant on the platform. Platform staff only, on the central domain. */
    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Tenant::class);

        return JsonResource::collection(
            Tenant::query()->orderBy('name')->get(['id', 'name', 'slug', 'created_at'])
        );
    }

    /**
     * Creates the tenant and invites its owner. The owner account itself is
     * only created when they accept, so nobody but them ever knows their
     * password — the same rule as inviting a colleague.
     */
    public function store(StoreTenantRequest $request, TenantContext $context): JsonResponse
    {
        $this->authorize('create', Tenant::class);

        [$tenant, $invitation, $token] = DB::transaction(function () use ($request, $context) {
            $tenant = Tenant::create($request->safe()->only(['name', 'slug']));

            // BelongsToTenant stamps from the context, and on the central
            // domain there isn't one — so the invitation is created inside
            // the new tenant's context rather than passing tenant_id around.
            [$invitation, $token] = $context->runFor($tenant, fn () => Invitation::issue(
                $request->string('owner_email')->value(),
                UserRole::Owner,
                $request->user(),
            ));

            return [$tenant, $invitation, $token];
        });

        Notification::route('mail', $invitation->email)
            ->notify(InvitationIssued::for($invitation, $token));

        return response()->json([
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'owner_invited' => $invitation->email,
        ], 201);
    }
}
