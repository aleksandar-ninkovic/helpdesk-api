<?php

namespace App\Http\Controllers;

use App\Http\Resources\ConversationResource;
use App\Models\Conversation;
use App\Search\Contracts\ConversationSearch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ConversationSearchController extends Controller
{
    /**
     * Full-text search across the tenant's conversations.
     *
     * The index supplies ids and highlights; the conversations themselves are
     * re-read from the database and re-filtered by what this agent may see, so
     * a stale or over-broad index cannot widen access.
     */
    public function __invoke(Request $request, ConversationSearch $search): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:200'],
        ]);

        $hits = $search->search($validated['q'], config('search.max_results'));

        if ($hits === []) {
            return ConversationResource::collection([]);
        }

        $ids = array_map(fn ($hit) => $hit->conversationId, $hits);

        // The index narrows; the database authorizes. Every result is re-read
        // through visibleTo and the tenant scope, so an agent cannot reach a
        // conversation in an inbox they don't belong to even if the index
        // returns it — and a stale document naming a deleted conversation
        // simply disappears here.
        //
        // Deliberately not reimplemented as an inbox filter in the query: two
        // authorization paths that must agree is exactly the shape that
        // produced the central-domain leak, and this keeps one of them.
        $conversations = Conversation::query()
            ->visibleTo($request->user())
            ->whereIn('id', $ids)
            ->with(['inbox', 'contact', 'assignee'])
            ->get();

        $snippets = collect($hits)->keyBy(fn ($hit) => $hit->conversationId);

        // Relevance order comes from the index, and the database returns rows
        // in its own order, so it has to be reapplied here.
        $ordered = $conversations
            ->sortBy(fn (Conversation $c) => array_search($c->id, $ids, true))
            ->values();

        $ordered->each(function (Conversation $c) use ($snippets) {
            $c->search_snippet = $snippets[$c->id]->snippet ?? null;
        });

        return ConversationResource::collection($ordered);
    }
}
