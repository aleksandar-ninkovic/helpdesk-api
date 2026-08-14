<?php

namespace App\Models\Concerns;

use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Marks a model as owned by a tenant: queries are scoped to the current
 * tenant, and new records are stamped with it automatically.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (self $model) {
            if ($model->getAttribute($model->getTenantColumn()) === null) {
                $model->setAttribute(
                    $model->getTenantColumn(),
                    app(TenantContext::class)->id()
                );
            }
        });
    }

    public function getTenantColumn(): string
    {
        return 'tenant_id';
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Escape hatch for operator tooling that genuinely needs cross-tenant
     * reads. Named explicitly so it's greppable in review — an accidental
     * bypass should be obvious, not incidental.
     *
     * @return Builder<static>
     */
    public static function acrossAllTenants(): Builder
    {
        return static::withoutGlobalScope(TenantScope::class);
    }
}
