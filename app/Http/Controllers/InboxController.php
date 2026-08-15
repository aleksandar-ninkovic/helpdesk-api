<?php

namespace App\Http\Controllers;

use App\Http\Resources\InboxResource;
use App\Models\Inbox;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InboxController extends Controller
{
    /**
     * Inboxes the caller may work. Admins get the tenant's full set; agents
     * get only their memberships.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $inboxes = $user->hasFullTenantAccess()
            ? Inbox::query()->orderBy('name')->get()
            : $user->inboxes()->orderBy('name')->get();

        return InboxResource::collection($inboxes);
    }
}
