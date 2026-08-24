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

    /**
     * Records that this mail was routed and turned into a message.
     *
     * The tenant is set here rather than on receipt, because the webhook
     * arrives on the central domain and which tenant it belongs to is only
     * known once the recipient address has been resolved.
     */
    public function markProcessed(Tenant $tenant): void
    {
        $this->update(['tenant_id' => $tenant->getKey(), 'status' => self::STATUS_PROCESSED]);
    }

    /**
     * Records that no inbox in any tenant matched the recipient.
     *
     * Not a failure to retry: nothing about redelivering it would change the
     * answer, so it is kept for someone to look at instead.
     *
     * @param  string  $reason  why it could not be routed, for a human reader
     */
    public function markUnroutable(string $reason): void
    {
        $this->update(['status' => self::STATUS_UNROUTABLE, 'error' => $reason]);
    }

    /**
     * Records that processing threw.
     *
     * @param  string  $reason  the exception message, kept so a stuck mail can
     *                          be diagnosed without re-running the job
     */
    public function markFailed(string $reason): void
    {
        $this->update(['status' => self::STATUS_FAILED, 'error' => $reason]);
    }
}
