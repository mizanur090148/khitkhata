<?php

namespace App\Scopes;

use App\Models\Factory;
use App\Models\SupplierRfq;
use App\Support\Access;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Isolation for tables keyed by factory_code (and party_code).
 */
class FactoryCodeScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = Access::user();
        if (!$user) {
            return;
        }

        $table = $model->getTable();

        // Suppliers answer quotation requests from any factory.
        if ($model instanceof SupplierRfq && $user->role === 'sup') {
            return;
        }

        if (Access::isVendor($user) && !$model instanceof SupplierRfq) {
            $parties = Access::vendorParties($user);
            if ($parties->isEmpty()) {
                $builder->whereRaw('1 = 0');

                return;
            }

            $codes = Factory::whereIn('id', $parties->pluck('factory_id'))->pluck('code', 'id');

            $builder->where(function (Builder $q) use ($parties, $codes, $table) {
                foreach ($parties as $party) {
                    $q->orWhere(fn (Builder $w) => $w
                        ->where("{$table}.factory_code", $codes[$party->factory_id] ?? '')
                        ->where("{$table}.party_code", $party->code));
                }
            });

            return;
        }

        $code = Access::factoryCode($user);

        $code
            ? $builder->where("{$table}.factory_code", $code)
            : $builder->whereRaw('1 = 0');
    }
}
