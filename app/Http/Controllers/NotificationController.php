<?php

namespace App\Http\Controllers;

use App\Http\Resources\NotificationResource;
use App\Models\Conversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The agent's own notifications: an unseen count for the header, and the list
 * behind it.
 *
 * No policy anywhere here. Every query runs through the authenticated user's
 * own relation, so there is no other person's notifications a request could
 * reach — and the model is tenant-scoped besides, which is the belt to that
 * brace.
 */
class NotificationController extends Controller
{
    /**
     * The most recent notifications, with the unread count beside them.
     *
     * Both in one response because the header needs the count on every poll
     * and the list right after it; two endpoints would mean two round trips
     * for one piece of UI.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $notifications = $user->notifications()->limit(20)->get();

        // Resolved here rather than stored in the payload, so an erased or
        // renamed conversation is reflected without anything being rewritten.
        // Only the ones still reachable are shown: a conversation merged away
        // or moved out of this agent's inboxes is not something to link to.
        $reachable = Conversation::query()
            ->visibleTo($user)
            ->notMerged()
            ->whereIn('id', $notifications->pluck('data.conversation_id')->filter()->unique())
            ->pluck('id')
            ->all();

        return response()->json([
            'data' => NotificationResource::collection(
                $notifications->filter(
                    fn ($notification) => in_array($notification->data['conversation_id'] ?? null, $reachable, true)
                )->values()
            ),
            'meta' => ['unread' => $user->unreadNotifications()->count()],
        ]);
    }

    /**
     * Marks everything read.
     *
     * All at once rather than per notification: the count exists to say "there
     * is something new", and opening the list is the act that answers it.
     */
    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(status: 204);
    }
}
