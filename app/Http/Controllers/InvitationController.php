<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\Invitations\AcceptInvitationRequest;
use App\Http\Requests\Invitations\StoreInvitationRequest;
use App\Http\Resources\InvitationResource;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationIssued;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class InvitationController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Invitation::class);

        return InvitationResource::collection(
            Invitation::query()->pending()->with('invitedBy')->latest()->get()
        );
    }

    public function store(StoreInvitationRequest $request): JsonResponse
    {
        $this->authorize('create', Invitation::class);

        [$invitation, $token] = Invitation::issue(
            $request->string('email')->value(),
            $request->enum('role', UserRole::class),
            $request->user(),
        );

        Notification::route('mail', $invitation->email)
            ->notify(InvitationIssued::for($invitation, $token));

        return InvitationResource::make($invitation)
            ->response()
            ->setStatusCode(201);
    }

    public function destroy(Invitation $invitation): Response
    {
        $this->authorize('delete', $invitation);

        $invitation->delete();

        return response()->noContent();
    }

    /**
     * Public: shows who an invitation is for, so the accept screen can be
     * addressed to them. Deliberately exposes nothing beyond what whoever
     * holds the link was already told in the email.
     */
    public function show(string $token, TenantContext $context): JsonResponse
    {
        $invitation = $this->pendingInvitationOrFail($token);

        return response()->json([
            'email' => $invitation->email,
            'role' => $invitation->role,
            'tenant' => $context->currentOrFail()->name,
        ]);
    }

    /**
     * Public: turns an invitation into an account and signs the new user in.
     * This is the only way a user is created.
     */
    public function accept(AcceptInvitationRequest $request, string $token): JsonResponse
    {
        $invitation = $this->pendingInvitationOrFail($token);

        $user = DB::transaction(function () use ($request, $invitation) {
            $user = User::create([
                'name' => $request->string('name')->value(),
                // From the invitation, never the request: accepting must not
                // be redirectable to a different address.
                'email' => $invitation->email,
                'password' => $request->string('password')->value(),
                'role' => $invitation->role,
            ]);

            $invitation->forceFill(['accepted_at' => now()])->save();

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return response()->json($user, 201);
    }

    /**
     * Looked up by hash, and scoped to the current tenant by TenantScope —
     * a token issued by one tenant is not even visible on another's subdomain.
     */
    private function pendingInvitationOrFail(string $token): Invitation
    {
        $invitation = Invitation::query()
            ->where('token_hash', Invitation::hashToken($token))
            ->first();

        abort_if($invitation === null || ! $invitation->isPending(), 404);

        return $invitation;
    }
}
