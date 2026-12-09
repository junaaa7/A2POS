<?php

namespace App\Domain\Tenant;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            $context = app(TenantContext::class);

            if ($context->hasTenant()) {
                $builder->where(
                    $builder->getModel()->getTable() . '.tenant_id',
                    $context->tenantId()
                );
            }
        });

        static::creating(function (Model $model) {
            $context = app(TenantContext::class);

            if ($context->hasTenant() && empty($model->tenant_id)) {
                $model->tenant_id = $context->tenantId();
            }
        });
    }
}