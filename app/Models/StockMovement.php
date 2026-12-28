<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One stock change caused by one order line. Rows are only ever added. */
class StockMovement extends Model
{
    public const RESERVE = 'reserve';

    public const RELEASE = 'release';

    public $timestamps = false;

    protected $fillable = ['order_id', 'product_id', 'type', 'quantity', 'trace_id'];
}
