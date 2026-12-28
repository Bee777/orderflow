<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $sku
 * @property string $name
 * @property int $price_cents
 * @property int $stock
 */
class Product extends Model
{
    protected $fillable = ['sku', 'name', 'price_cents', 'stock'];

    protected $casts = ['price_cents' => 'integer', 'stock' => 'integer'];
}
