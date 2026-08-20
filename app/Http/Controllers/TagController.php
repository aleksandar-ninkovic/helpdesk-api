<?php

namespace App\Http\Controllers;

use App\Actions\MergeTags;
use App\Enums\AuditAction;
use App\Http\Requests\Tags\MergeTagRequest;
use App\Http\Requests\Tags\StoreTagRequest;
use App\Http\Resources\TagResource;
use App\Models\AuditLog;
use App\Models\Tag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TagController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return TagResource::collection(
            Tag::query()
                ->withCount('taggables')
                // Most-used first: the picker wants the tags people actually
                // reach for, and the admin screen wants the long tail visible
                // at the bottom, which is the same order read from the end.
                ->orderByDesc('taggables_count')
                ->orderBy('name')
                ->get()
        );
    }

    public function store(StoreTagRequest $request): JsonResponse
    {
        $this->authorize('create', Tag::class);

        $tag = Tag::create($request->only(['name', 'colour']));

        return TagResource::make($tag->loadCount('taggables'))->response()->setStatusCode(201);
    }

    public function update(StoreTagRequest $request, Tag $tag): TagResource
    {
        // Renaming changes what every colleague already applied, which is why
        // it is curation rather than use.
        $this->authorize('update', $tag);

        $tag->update($request->only(['name', 'colour']));

        return TagResource::make($tag->loadCount('taggables'));
    }

    public function destroy(Tag $tag): JsonResponse
    {
        $this->authorize('delete', $tag);

        // Counted before the delete, because the cascade is about to make it
        // unanswerable — and how much was unapplied is the part of this a
        // tenant would query afterwards.
        $taggings = $tag->taggables()->count();

        // The pivot cascades, so this unapplies it everywhere. Deliberate:
        // a tag nobody can apply and nothing carries is not worth keeping,
        // and merge is the option for anyone who wants the taggings kept.
        $tag->delete();

        AuditLog::record(AuditAction::TagDeleted, $tag, ['taggings' => $taggings]);

        return response()->json(status: 204);
    }

    public function merge(MergeTagRequest $request, Tag $tag, MergeTags $merge): TagResource
    {
        $this->authorize('merge', $tag);

        $winner = Tag::findOrFail($request->integer('into'));

        $moved = $tag->taggables()->count();

        $merge($tag, $winner);

        // The subject is the tag that survived, since that is the row someone
        // will be looking at when they wonder where the other one went.
        AuditLog::record(AuditAction::TagMerged, $winner, [
            'merged_id' => $tag->getKey(),
            'taggings' => $moved,
        ]);

        return TagResource::make($winner->loadCount('taggables'));
    }
}
