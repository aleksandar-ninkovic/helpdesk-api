<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class UserController extends Controller
{
    /**
     * The tenant's staff, for assigning conversations to.
     *
     * Any authenticated member may read it — you cannot hand work to a
     * colleague you are not allowed to see the name of. TenantScope confines
     * it to the caller's own tenant, and platform admins never reach it since
     * they can't authenticate on a tenant subdomain at all.
     */
    public function index(): AnonymousResourceCollection
    {
        return UserResource::collection(
            User::query()->orderBy('name')->get()
        );
    }
}
