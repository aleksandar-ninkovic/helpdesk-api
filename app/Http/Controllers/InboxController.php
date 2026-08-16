<?php

namespace App\Http\Controllers;

use App\Http\Requests\Inboxes\StoreInboxRequest;
use App\Http\Requests\Inboxes\UpdateInboxRequest;
use App\Http\Resources\InboxResource;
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

    public function store(StoreInboxRequest $request): InboxResource
    {
        $this->authorize('create', Inbox::class);

        $inbox = Inbox::create($request->safe()->only(['name', 'address', 'channel']));
        $inbox->members()->sync($request->input('member_ids', []));

        return InboxResource::make($inbox->load('members'));
    }

    public function update(UpdateInboxRequest $request, Inbox $inbox): InboxResource
    {
        $this->authorize('update', $inbox);

        $inbox->update($request->safe()->only(['name', 'address', 'channel']));

        // Only touch membership when the client actually sent it: an omitted
        // key means "leave it alone", where an empty array means "nobody".
        if ($request->has('member_ids')) {
            $inbox->members()->sync($request->input('member_ids', []));
        }

        return InboxResource::make($inbox->load('members'));
    }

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

        return response()->noContent();
    }
}
