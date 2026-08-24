<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Http\Requests\CannedResponses\StoreCannedResponseRequest;
use App\Http\Resources\CannedResponseResource;
use App\Messages\CannedResponseRenderer;
use App\Models\AuditLog;
use App\Models\CannedResponse;
use App\Models\Conversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CannedResponseController extends Controller
{
    /**
     * The agent's own list, or — for an admin who asks — every response in the
     * tenant.
     *
     * Not the default even for admins: the composer picker is for inserting,
     * and filling it with fifty colleagues' shorthand would make it useless.
     * The management screen asks for the wider list explicitly.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $all = $request->boolean('all') && $request->user()->can('viewAll', CannedResponse::class);

        return CannedResponseResource::collection(
            CannedResponse::query()
                ->with('owner')
                ->unless($all, fn ($query) => $query->visibleTo($request->user()))
                // Shared first: they are the tenant's approved wording, and an
                // agent's own shorthand is the exception rather than the norm.
                ->orderByRaw('user_id IS NOT NULL')
                ->orderBy('name')
                ->get()
        );
    }

    /**
     * The placeholders a reply may contain.
     *
     * Served rather than duplicated in the editor, so the list agents are
     * offered cannot drift from the list that actually gets substituted.
     */
    public function placeholders(): JsonResponse
    {
        return response()->json(['data' => CannedResponseRenderer::TOKENS]);
    }

    /**
     * Creates a reply, personal by default.
     *
     * Whether it may be shared is checked against the flag rather than after
     * the fact, since creating a shared response is the privileged act.
     */
    public function store(StoreCannedResponseRequest $request): JsonResponse
    {
        ['shared' => $shared, 'attributes' => $attributes] = $request->payload();

        $this->authorize('create', [CannedResponse::class, $shared]);

        $response = CannedResponse::create($attributes);

        return CannedResponseResource::make($response)->response()->setStatusCode(201);
    }

    /**
     * Edits a reply's name, shortcode or body.
     *
     * Sharing is not changed here — moving a personal reply to the shared set
     * is promote(), which is a narrower permission.
     */
    public function update(StoreCannedResponseRequest $request, CannedResponse $cannedResponse): CannedResponseResource
    {
        $this->authorize('update', $cannedResponse);

        ['shared' => $shared, 'attributes' => $attributes] = $request->payload();

        // Moving a personal response into the shared set is publishing it to
        // every colleague, so it needs the same permission as creating one
        // there rather than riding in on ownership of the original.
        if ($shared !== $cannedResponse->isShared()) {
            $this->authorize('create', [CannedResponse::class, $shared]);
        }

        $cannedResponse->update($attributes);

        return CannedResponseResource::make($cannedResponse);
    }

    /** Deletes a reply. Nothing already sent using it is affected. */
    public function destroy(CannedResponse $cannedResponse): JsonResponse
    {
        $this->authorize('delete', $cannedResponse);

        // Whether it was shared decides whether this affected the whole tenant
        // or only its author, and the row is about to stop being able to say.
        $wasShared = $cannedResponse->user_id === null;

        $cannedResponse->delete();

        AuditLog::record(AuditAction::CannedResponseDeleted, $cannedResponse, [
            'shared' => $wasShared,
        ]);

        return response()->json(status: 204);
    }

    /**
     * Publishes a personal response to the whole tenant.
     *
     * A move, not a copy. The author keeps access — a shared response is
     * visible to everyone — so nothing is taken from them, and there is no
     * second copy to drift out of step with the first.
     */
    public function promote(CannedResponse $cannedResponse): CannedResponseResource
    {
        $this->authorize('promote', $cannedResponse);

        $author = $cannedResponse->user_id;

        $cannedResponse->update(['user_id' => null]);

        AuditLog::record(AuditAction::CannedResponsePromoted, $cannedResponse, [
            'promoted_from' => $author,
        ]);

        return CannedResponseResource::make($cannedResponse->fresh()->load('owner'));
    }

    /**
     * The response with its placeholders filled for one conversation.
     *
     * Rendered here rather than in the browser: the values come from records
     * the client does not necessarily hold, and the agent should see the real
     * text before it goes anywhere near a customer.
     */
    public function render(
        Request $request,
        Conversation $conversation,
        CannedResponse $cannedResponse,
        CannedResponseRenderer $renderer,
    ): JsonResponse {
        $this->authorize('reply', $conversation);

        abort_unless(
            CannedResponse::query()
                ->visibleTo($request->user())
                ->whereKey($cannedResponse->getKey())
                ->exists(),
            404
        );

        return response()->json([
            'data' => [
                'id' => $cannedResponse->id,
                'body' => $renderer->render(
                    $cannedResponse,
                    $conversation->load(['contact', 'inbox', 'tenant']),
                    $request->user(),
                ),
            ],
        ]);
    }
}
