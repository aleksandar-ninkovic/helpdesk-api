<?php

namespace App\Http\Controllers;

use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class TenantController extends Controller
{
    /**
     * The tenant the current host resolves to.
     *
     * Public on purpose: the SPA needs it before anyone has logged in, to
     * show which tenant they're signing into. Only presentational fields
     * are exposed — an unauthenticated caller learns nothing beyond what
     * the subdomain already told them.
     */
    public function show(TenantContext $context): JsonResponse|Response
    {
        $tenant = $context->current();

        // Central domain: a valid state, not an error.
        if ($tenant === null) {
            return response()->noContent();
        }

        return response()->json([
            'name' => $tenant->name,
            'slug' => $tenant->slug,
        ]);
    }
}
