<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * @property string $disk
 * @property string $path
 * @property string $filename
 * @property ?string $mime_type
 * @property int $size_bytes
 * @property string $disposition
 */
class Attachment extends Model
{
    use BelongsToTenant, HasFactory;

    public const DISPOSITION_ATTACHMENT = 'attachment';

    public const DISPOSITION_INLINE = 'inline';

    protected $fillable = [
        'disk',
        'path',
        'filename',
        'mime_type',
        'size_bytes',
        'checksum',
        'disposition',
        'content_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }

    /**
     * @return BelongsTo<Message, $this>
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    /**
     * Whether this file is part of the message body rather than an attachment
     * to it — an embedded image referenced by its content id.
     *
     * @return bool true for inline parts, which the UI lists separately or
     *              not at all
     */
    public function isInline(): bool
    {
        return $this->disposition === self::DISPOSITION_INLINE;
    }

    /**
     * Deletes the stored bytes as well as the row.
     *
     * Kept together deliberately. A row deleted without its object leaves a
     * file nobody can reach and nobody will remember — which is exactly what
     * an erasure request must not leave behind, and exactly what happens when
     * the two steps live in separate places and only one gets called.
     */
    public function purge(): void
    {
        Storage::disk($this->disk)->delete($this->path);

        $this->delete();
    }
}
