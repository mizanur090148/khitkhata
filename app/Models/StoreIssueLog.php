<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class StoreIssueLog extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'factory_id',
        'item_code',
        'date_label',
        'machine_code',
        'qty',
        'issued_by',
    ];
}

