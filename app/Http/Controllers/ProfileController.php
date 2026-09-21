<?php

namespace App\Http\Controllers;

use App\Http\Requests\Users\UpdateProfileRequest;
use App\Http\Resources\UserResource;

class ProfileController extends Controller
{
    /**
     * The signed-in person editing their own details.
     *
     * No policy and no route parameter: the subject is whoever holds the
     * session, so there is no target to authorise against. Changing someone
     * *else* is UserController, where the authority rule applies.
     *
     * Not audited, deliberately. The audit log records privileged acts, and
     * someone correcting the spelling of their own surname is not one: every
     * entry like that is noise in front of the entries that matter.
     */
    public function update(UpdateProfileRequest $request): UserResource
    {
        $user = $request->user();

        $user->update($request->safe()->only([
            'name',
            'first_name',
            'last_name',
            'phone',
            'email_notifications',
            'accepts_assignments',
        ]));

        return UserResource::make($user);
    }
}
