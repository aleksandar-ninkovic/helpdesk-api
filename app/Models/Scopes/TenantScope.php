<?php

namespace App\Models\Scopes;

use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Constrains every query on a tenant-owned model to the current tenant.
 *
 * When no tenant is resolved (central domain, console commands, queued jobs
 * that haven't set context) the scope deliberately does *not* filter, since
 * operator tooling legitimately needs to see across tenants. That makes
 * "no context" the dangerous state, which is why tenant HTTP routes are
 * guarded by ResolveTenant and jobs should use TenantContext::runFor().
 */
class TenantScope implements Scope
{
    /**
     * Narrows every query on a tenant-owned model to the current tenant.
     *
     * Returns without touching the builder when no tenant is resolved, which
     * is the inversion the class docblock warns about: no context means no
     * filtering, not an empty result.
     *
     * @param  Builder<Model>  $builder  the query being built
     */
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);

        if (! $context->check()) {
            return;
        }

        $builder->where(
            $model->qualifyColumn($model->getTenantColumn()),
            $context->id()
        );
    }
}
