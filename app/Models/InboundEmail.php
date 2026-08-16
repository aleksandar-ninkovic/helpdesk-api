<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Raw mail as it arrived, before anything was understood about it.
 *
 * Deliberately not tenant-scoped: it's written before the tenant is known, and
 * a message addressed to nobody we recognise has no tenant at all. That's why
 * this doesn't use BelongsToTenant — the trait would stamp whatever context
 * happened to be active, which here is either none or wrong.
 */
class InboundEmail extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSED = 'processed';

    /** Addressed to no inbox we know. Kept for inspection, never retried. */
    public const STATUS_UNROUTABLE = 'unroutable';

    public const STATUS_FAILED = 'failed';

    /** Redelivery of something already handled. */
    public const STATUS_DUPLICATE = 'duplicate';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'raw',
        'message_id',
        'status',
        'error',
    ];

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function markProcessed(Tenant $tenant): void
    {
        $this->update(['tenant_id' => $tenant->getKey(), 'status' => self::STATUS_PROCESSED]);
    }

    public function markUnroutable(string $reason): void
    {
        $this->update(['status' => self::STATUS_UNROUTABLE, 'error' => $reason]);
    }

    public function markFailed(string $reason): void
    {
        $this->update(['status' => self::STATUS_FAILED, 'error' => $reason]);
    }
}
