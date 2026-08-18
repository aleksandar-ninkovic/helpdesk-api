<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttachmentController extends Controller
{
    /**
     * Streams a file back to an agent allowed to see the conversation it
     * belongs to.
     *
     * Served through the application rather than a signed bucket URL. It keeps
     * authorization in one place — the same reason search re-reads its results
     * from the database — and means the bucket never has to be reachable from
     * a browser. A signed URL is worth adding for large files later, but it is
     * a bearer token for as long as it lives, and that is a different set of
     * trade-offs than "the session that asked is allowed to have this".
     *
     * Route model binding applies the tenant scope, so an attachment belonging
     * to another tenant is a 404 before any of this runs.
     */
    public function __invoke(Attachment $attachment): StreamedResponse
    {
        $this->authorize('view', $attachment->message->conversation);

        return Storage::disk($attachment->disk)->download(
            $attachment->path,
            $attachment->filename,
            [
                // Never the stored mime type. That value came from whoever
                // sent the file, and an HTML or SVG attachment served as its
                // own type is stored XSS against the tenant looking at it.
                // The browser is told bytes, and told not to guess.
                'Content-Type' => 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
