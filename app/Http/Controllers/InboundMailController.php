<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessInboundEmail;
use App\Models\InboundEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InboundMailController extends Controller
{
    /**
     * Accepts raw MIME and answers immediately.
     *
     * Nothing is parsed here on purpose. Providers time out and then redeliver,
     * so the request does the least it can — persist what arrived and queue the
     * work — and everything fallible happens in the job, where a failure leaves
     * the original to retry from.
     *
     * Raw MIME rather than a provider's JSON shape keeps this vendor-neutral;
     * a provider that posts its own format gets a thin adapter in front.
     */
    public function store(Request $request): JsonResponse
    {
        $raw = $request->getContent();

        if (blank($raw)) {
            return response()->json(['message' => 'Empty body.'], 422);
        }

        // Pulled out here only so redelivery can be recognised by the unique
        // index; the job does the real parsing.
        $messageId = $this->peekMessageId($raw);

        $existing = $messageId === null
            ? null
            : InboundEmail::where('message_id', $messageId)->first();

        if ($existing !== null) {
            // Already have it. Answering 2xx stops the provider retrying, which
            // is what we want — this isn't an error, it's a duplicate.
            return response()->json(['status' => 'duplicate'], 202);
        }

        $inbound = InboundEmail::create([
            'raw' => $raw,
            'message_id' => $messageId,
            'status' => InboundEmail::STATUS_PENDING,
        ]);

        ProcessInboundEmail::dispatch($inbound);

        return response()->json(['status' => 'accepted'], 202);
    }

    /** Cheap header scan; the job parses properly. */
    private function peekMessageId(string $raw): ?string
    {
        if (preg_match('/^Message-ID:\s*<([^>]+)>/mi', $raw, $matches) !== 1) {
            return null;
        }

        return trim($matches[1]) ?: null;
    }
}
