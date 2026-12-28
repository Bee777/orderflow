<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $user_id
 * @property string $key
 * @property string $request_hash
 * @property int $order_id
 * @property string $response_body the exact JSON first returned
 */
class IdempotencyKey extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'key', 'request_hash', 'order_id', 'response_body'];
}
