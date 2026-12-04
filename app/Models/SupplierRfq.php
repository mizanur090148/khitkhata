<?php

namespace App\Models;

use App\Scopes\FactoryCodeScope;
use Illuminate\Database\Eloquent\Model;

class SupplierRfq extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new FactoryCodeScope());
    }

    protected $fillable = [
        'rfq_no',
        'factory_code',
        'category',
        'item_name',
        'qty_label',
        'area',
        'phone',
        'need_by_label',
        'status',
        'quoted_price',
        'delivery_days',
        'note',
    ];
}

