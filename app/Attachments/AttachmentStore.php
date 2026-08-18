<?php

namespace App\Attachments;

use App\Models\Attachment;
use App\Models\Message;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The one way a file becomes an attachment.
 *
 * Everything that decides where bytes land is here, so no caller ever chooses
 * a storage key. That matters more than it sounds: a filename arriving by
 * email is attacker-controlled, and using it as a path invites traversal,
 * collisions between tenants, and names the filesystem interprets. The sender's
 * name survives only as the label we offer on the way back out.
 */
class AttachmentStore
{
    /**
     * @param  string  $contents  the raw bytes
     *
     * @throws AttachmentTooLarge
     */
    public function store(
        Message $message,
        string $contents,
        string $filename,
        ?string $mimeType = null,
        string $disposition = Attachment::DISPOSITION_ATTACHMENT,
        ?string $contentId = null,
    ): Attachment {
        $size = strlen($contents);
        $limit = (int) config('attachments.max_bytes');

        if ($size > $limit) {
            throw new AttachmentTooLarge($filename, $size, $limit);
        }

        $disk = (string) config('attachments.disk');
        $path = $this->key($message, $filename);

        // Fails loudly. The s3 disk is configured with throw => false, which
        // returns false on failure — a silent one here would leave a row
        // pointing at an object that was never written, and nothing would find
        // out until someone clicked download.
        if (Storage::disk($disk)->put($path, $contents) === false) {
            throw new RuntimeException("Could not write attachment to {$disk}:{$path}");
        }

        return $message->attachments()->create([
            'disk' => $disk,
            'path' => $path,
            'filename' => $this->safeFilename($filename),
            'mime_type' => $mimeType,
            'size_bytes' => $size,
            'checksum' => hash('sha256', $contents),
            'disposition' => $disposition,
            'content_id' => $contentId,
        ]);
    }

    /**
     * Where the bytes go.
     *
     * Tenant first, so everything belonging to one tenant shares a prefix —
     * which is what makes offboarding a prefix delete rather than a walk over
     * every row hoping none was missed.
     */
    private function key(Message $message, string $filename): string
    {
        $extension = $this->safeExtension($filename);

        return sprintf(
            'tenants/%d/messages/%d/%s%s',
            $message->tenant_id,
            $message->getKey(),
            (string) Str::ulid(),
            $extension === '' ? '' : '.'.$extension,
        );
    }

    /**
     * Kept only for debugging convenience — the stored mime type is what
     * anything actually reads. Restricted hard because it ends up in a path.
     */
    private function safeExtension(string $filename): string
    {
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        return preg_match('/^[a-z0-9]{1,10}$/', $extension) === 1 ? $extension : '';
    }

    /**
     * The name offered on download. Stripped of anything that would let it
     * escape a directory or break the Content-Disposition header it lands in.
     */
    private function safeFilename(string $filename): string
    {
        $filename = basename(str_replace('\\', '/', $filename));
        $filename = preg_replace('/[\x00-\x1F\x7F"]+/u', '', $filename) ?? '';
        $filename = trim($filename);

        return $filename === '' ? 'attachment' : Str::limit($filename, 200, '');
    }
}
