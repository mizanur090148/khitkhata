<?php

namespace App\Scopes;

use App\Models\SubcontractOrder;
use App\Support\Access;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Isolation for rows that belong to a tenant only through their order.
 */
class ViaOrderScope implements Scope
{
    public function __construct(
        private readonly string $column = 'order_no',
        private readonly string $orderKey = 'order_no',
    ) {}

    public function apply(Builder $builder, Model $model): void
    {
        if (!Access::user()) {
            return;
        }

        $builder->whereIn(
            $model->getTable() . '.' . $this->column,
            SubcontractOrder::query()->select('subcontract_orders.' . $this->orderKey)->toBase()
        );
    }
}
