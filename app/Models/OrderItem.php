<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $order_id
 * @property int $product_id
 * @property int $quantity
 * @property int $unit_price_cents
 */
class OrderItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['order_id', 'product_id', 'quantity', 'unit_price_cents'];

    protected $casts = ['product_id' => 'integer', 'quantity' => 'integer', 'unit_price_cents' => 'integer'];
}
