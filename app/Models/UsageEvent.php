<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One metered thing that happened.
 *
 * Append-only and never personal: tenant id, a metric name, a quantity and a
 * time. That constraint is what lets an erasure request coexist with a table
 * nobody is allowed to rewrite.
 *
 * @property int $tenant_id
 * @property string $metric
 * @property int $quantity
 */
class UsageEvent extends Model
{
    use BelongsToTenant;

    /** Written once, never revised, so there is nothing for an updated_at to say. */
    const UPDATED_AT = null;

    protected $fillable = ['metric', 'quantity', 'occurred_at', 'idempotency_key'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'quantity' => 'integer',
        ];
    }

    /**
     * Records usage, at most once per idempotency key.
     *
     * The key matters more than it looks. A queued job that times out and
     * retries would otherwise meter the same work twice, and nothing
     * downstream could tell the difference between that and genuine usage —
     * an over-charge with no evidence of being one.
     */
    public static function record(
        string $metric,
        int $quantity,
        ?string $idempotencyKey = null,
        ?Carbon $occurredAt = null,
    ): void {
        static::query()->insertOrIgnore([
            'tenant_id' => app(TenantContext::class)->currentOrFail()->getKey(),
            'metric' => $metric,
            'quantity' => $quantity,
            'occurred_at' => ($occurredAt ?? now())->toDateTimeString(),
            'idempotency_key' => $idempotencyKey,
            'created_at' => now()->toDateTimeString(),
        ]);
    }
}
