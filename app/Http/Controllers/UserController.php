<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\Users\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class UserController extends Controller
{
    /**
     * The tenant's staff.
     *
     * Active only by default, because the main caller is the conversation
     * assignee picker and offering someone who can no longer sign in would be
     * a bug. The admin screen asks for the fuller set explicitly — the
     * dangerous default is the one you have to request.
     *
     * Any authenticated member may read it: you cannot hand work to a
     * colleague whose name you aren't allowed to see. TenantScope confines it.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $users = User::query()
            ->unless(
                $request->boolean('include_deactivated'),
                fn ($query) => $query->active()
            )
            ->orderBy('name')
            ->get();

        return UserResource::collection($users);
    }

    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        $role = $request->enum('role', UserRole::class);

        $this->authorize('assignRole', [$user, $role]);

        $user->update(['role' => $role]);

        return UserResource::make($user);
    }

    public function deactivate(User $user): UserResource
    {
        $this->authorize('deactivate', $user);

        $user->update(['deactivated_at' => now()]);

        return UserResource::make($user);
    }

    public function reactivate(User $user): UserResource
    {
        $this->authorize('reactivate', $user);

        $user->update(['deactivated_at' => null]);

        return UserResource::make($user);
    }
}
