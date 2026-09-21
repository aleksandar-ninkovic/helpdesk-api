<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Http\Requests\Inboxes\StoreInboxRequest;
use App\Http\Requests\Inboxes\UpdateInboxRequest;
use App\Http\Resources\InboxResource;
use App\Models\AuditLog;
use App\Models\Inbox;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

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
            ? Inbox::query()->with('members')->orderBy('name')->get()
            : $user->inboxes()->with('members')->orderBy('name')->get();

        return InboxResource::collection($inboxes);
    }

    /** Creates an inbox and staffs it in one request. */
    public function store(StoreInboxRequest $request): InboxResource
    {
        $this->authorize('create', Inbox::class);

        $inbox = Inbox::create($request->safe()->only(['name', 'address', 'channel', 'signature', 'assignment_strategy']));
        $inbox->members()->sync($request->input('member_ids', []));

        // Membership only. The inbox's own columns still answer what it is;
        // who was given access is the part that disappears with the row.
        //
        // Channel was in here briefly and came out: it has a database-level
        // default, so the model that just created the row does not carry it
        // until refreshed, and the entry would have recorded null for every
        // inbox created without an explicit channel.
        AuditLog::record(AuditAction::InboxCreated, $inbox, [
            'members' => $inbox->members()->pluck('users.id')->all(),
        ]);

        return InboxResource::make($inbox->load('members'));
    }

    /**
     * Edits an inbox's details, signature and membership.
     *
     * Membership is only touched when the client sends it: an omitted key
     * means "leave it alone", where an empty array means "nobody".
     */
    public function update(UpdateInboxRequest $request, Inbox $inbox): InboxResource
    {
        $this->authorize('update', $inbox);

        $inbox->update($request->safe()->only(['name', 'address', 'channel', 'signature', 'assignment_strategy']));

        // Field names, not their values: one of them is the inbox address, and
        // this table does not keep addresses. Which fields moved is enough to
        // tell someone where to look.
        $changed = array_keys($inbox->getChanges());

        $attached = $detached = [];

        // Only touch membership when the client actually sent it: an omitted
        // key means "leave it alone", where an empty array means "nobody".
        if ($request->has('member_ids')) {
            $sync = $inbox->members()->sync($request->input('member_ids', []));
            $attached = $sync['attached'];
            $detached = $sync['detached'];
        }

        // Membership is access control, so who gained and lost it is the part
        // of an inbox edit most likely to be asked about later.
        AuditLog::record(AuditAction::InboxUpdated, $inbox, array_filter([
            'fields' => array_values(array_diff($changed, ['updated_at'])),
            'members_attached' => $attached,
            'members_detached' => $detached,
        ]));

        return InboxResource::make($inbox->load('members'));
    }

    /**
     * Deletes an empty inbox.
     *
     * Refuses with 409 while conversations remain, because the foreign key
     * cascades: reorganising inboxes must not destroy history by accident.
     */
    public function destroy(Inbox $inbox): Response
    {
        $this->authorize('delete', $inbox);

        // The foreign key says cascadeOnDelete, so this would take every
        // conversation in the inbox with it. Reorganising inboxes must not be
        // a way to destroy history by accident.
        abort_if(
            $inbox->conversations()->exists(),
            409,
            'This inbox still holds conversations, so it cannot be deleted.'
        );

        $inbox->delete();

        AuditLog::record(AuditAction::InboxDeleted, $inbox);

        return response()->noContent();
    }
}
