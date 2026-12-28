<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $public_id
 * @property int $user_id
 * @property OrderStatus $status
 * @property int $total_cents
 * @property string $trace_id
 * @property Carbon $created_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $cancelled_at
 * @property Collection<int, OrderItem> $items
 */
class Order extends Model
{
    protected $fillable = [
        'public_id', 'user_id', 'status', 'total_cents', 'trace_id', 'confirmed_at', 'cancelled_at',
    ];

    protected $casts = [
        'status' => OrderStatus::class,
        'total_cents' => 'integer',
        'confirmed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('product_id');
    }

    /**
     * Staff see every order, customers only their own.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->isStaff()) {
            $query->where('user_id', $user->id);
        }
    }
}
