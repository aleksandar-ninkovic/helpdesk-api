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
