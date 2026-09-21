<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * Deliberately thin: enough to pick a colleague from a list and, for the
     * admin screen, to see who they are and whether they can still act.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            // Colleagues only. This is here so staff can reach each other, and
            // it is why the token list a customer-facing template draws from
            // has no agent phone in it.
            'phone' => $this->phone,
            'role' => $this->role,
            // Their own preferences, echoed back so the profile screen is
            // showing what was stored rather than what it just sent.
            'email_notifications' => $this->email_notifications,
            'accepts_assignments' => $this->accepts_assignments,
            'deactivated_at' => $this->deactivated_at,
            // Coarse by design: maintained to a five-minute window, so it
            // answers "is this seat being used" without being a record of
            // when someone works.
            'last_seen_at' => $this->last_seen_at,
        ];
    }
}
