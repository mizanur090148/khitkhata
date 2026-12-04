<?php

namespace App\Scopes;

use App\Models\Party;
use App\Models\SubcontractOrder;
use App\Support\Access;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Isolation for tables carrying factory_id.
 * Unauthenticated context (console, seeders, public marketplace) is not filtered;
 * every portal route requires authentication.
 */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = Access::user();
        if (!$user) {
            return;
        }

        $table = $model->getTable();

        if (Access::isVendor($user)) {
            if ($model instanceof SubcontractOrder) {
                $builder->whereIn("{$table}.party_id", Access::vendorParties($user)->pluck('id'));
            } elseif ($model instanceof Party) {
                $builder->whereIn("{$table}.id", Access::vendorParties($user)->pluck('id'));
            } else {
                $builder->whereRaw('1 = 0');
            }

            return;
        }

        $factoryId = Access::factoryId($user);

        $factoryId
            ? $builder->where("{$table}.factory_id", $factoryId)
            : $builder->whereRaw('1 = 0');
    }
}
