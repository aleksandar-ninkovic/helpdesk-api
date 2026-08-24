<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Http\Requests\Users\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\AuditLog;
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

    /**
     * Changes someone's role.
     *
     * Authorized against the role being assigned as well as the target, or an
     * admin could grant authority they do not have themselves.
     */
    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        $role = $request->enum('role', UserRole::class);

        $this->authorize('assignRole', [$user, $role]);

        // Read before the write: the old role is the half of this that the
        // row itself will no longer be able to tell you afterwards.
        $from = $user->role;

        $user->update(['role' => $role]);

        AuditLog::record(AuditAction::UserRoleChanged, $user, [
            'from' => $from->value,
            'to' => $role->value,
        ]);

        return UserResource::make($user);
    }

    /**
     * Revokes someone's access without deleting them.
     *
     * Deletion would strip their name from every message they wrote, since
     * authorship is a polymorphic relation with no foreign key.
     */
    public function deactivate(User $user): UserResource
    {
        $this->authorize('deactivate', $user);

        $user->update(['deactivated_at' => now()]);

        AuditLog::record(AuditAction::UserDeactivated, $user);

        return UserResource::make($user);
    }

    /** Restores a deactivated colleague's access. */
    public function reactivate(User $user): UserResource
    {
        $this->authorize('reactivate', $user);

        $user->update(['deactivated_at' => null]);

        AuditLog::record(AuditAction::UserReactivated, $user);

        return UserResource::make($user);
    }
}
