<?php

namespace App\Http\Controllers;

use App\Messages\CannedResponseRenderer;
use App\Models\Conversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What will be appended to a reply on this conversation, already rendered.
 *
 * The composer shows it so an agent knows what is going out over their name.
 * A signature they cannot see is one they cannot notice is wrong — and since
 * it lands in the stored message rather than being added on the way out, "send
 * and check afterwards" means correcting a record rather than a draft.
 *
 * Rendered per conversation because the tokens need one: the contact's name,
 * the inbox, and the agent asking.
 */
class SignaturePreviewController extends Controller
{
    /**
     * @return JsonResponse `data.signature` is the rendered sign-off, or null
     *                      when this inbox has none
     */
    public function __invoke(
        Request $request,
        Conversation $conversation,
        CannedResponseRenderer $renderer,
    ): JsonResponse {
        $this->authorize('reply', $conversation);

        $signature = $conversation->inbox?->signature;

        return response()->json([
            'data' => [
                'signature' => blank($signature) ? null : trim($renderer->renderTemplate(
                    $signature,
                    $conversation->load(['contact', 'inbox', 'tenant']),
                    $request->user(),
                )),
            ],
        ]);
    }
}
