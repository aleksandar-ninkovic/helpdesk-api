<?php

namespace App\Http\Controllers;

use App\Http\Resources\TagResource;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Applying and removing tags.
 *
 * One controller for conversations and contacts because the vocabulary is
 * shared and so is the operation — two would be the same code twice, drifting.
 */
class TaggingController extends Controller
{
    public function storeOnConversation(Request $request, Conversation $conversation): AnonymousResourceCollection
    {
        $this->authorize('update', $conversation);

        return $this->apply($request, $conversation);
    }

    public function destroyOnConversation(Conversation $conversation, Tag $tag): JsonResponse
    {
        $this->authorize('update', $conversation);

        return $this->remove($conversation, $tag);
    }

    public function storeOnContact(Request $request, Contact $contact): AnonymousResourceCollection
    {
        return $this->apply($request, $contact);
    }

    public function destroyOnContact(Contact $contact, Tag $tag): JsonResponse
    {
        return $this->remove($contact, $tag);
    }

    /**
     * Takes a name rather than an id, and creates the tag if it is new.
     *
     * One request for "apply this tag", whether or not it existed. The
     * alternative — look up, branch, create, then apply — puts the decision in
     * the client, where every caller would have to make it the same way.
     */
    private function apply(Request $request, Model $subject): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60'],
        ]);

        $this->authorize('create', Tag::class);

        // Normalised first so "Billing" finds the existing "billing" rather
        // than trying to create a second one and hitting the unique index.
        $name = Tag::normalise($validated['name']);

        abort_if($name === '', 422, 'A tag needs a name.');

        $tag = Tag::firstOrCreate(['name' => $name]);

        // syncWithoutDetaching rather than attach: applying a tag something
        // already carries is a no-op, not a duplicate-key error. Agents will
        // do it, because the tag is right there in the list either way.
        $subject->tags()->syncWithoutDetaching([
            $tag->getKey() => ['applied_by_id' => $request->user()->getKey()],
        ]);

        return TagResource::collection($subject->fresh()->tags);
    }

    private function remove(Model $subject, Tag $tag): JsonResponse
    {
        $subject->tags()->detach($tag->getKey());

        // The tag itself survives with zero uses. Removing it here would
        // delete a tenant's vocabulary entry because one agent changed their
        // mind about one conversation; the admin screen is where unused tags
        // get cleared.
        return response()->json(status: 204);
    }
}
