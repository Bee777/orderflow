<?php

namespace App\Orders;

use App\Enums\OrderStatus;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\User;
use App\Support\PrimaryTransaction;

/**
 * Cancels or confirms an order. The order row is locked before its status is
 * checked, so competing requests decide one after another and only one wins.
 */
final readonly class ChangeOrderStatus
{
    public function __construct(private PrimaryTransaction $transaction, private StockLedger $stock) {}

    public function cancel(User $caller, string $publicId, string $traceId): Order
    {
        return $this->transaction->run(function () use ($caller, $publicId, $traceId): Order {
            $order = $this->lockForChange($caller, $publicId, OrderStatus::Cancelled);
            $order->update(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()]);
            $this->stock->release($order, $traceId);

            return $order;
        });
    }

    public function confirm(User $caller, string $publicId): Order
    {
        if (! $caller->isStaff()) {
            throw ApiException::staffOnly();
        }

        return $this->transaction->run(function () use ($caller, $publicId): Order {
            $order = $this->lockForChange($caller, $publicId, OrderStatus::Confirmed);
            $order->update(['status' => OrderStatus::Confirmed, 'confirmed_at' => now()]);

            return $order;
        });
    }

    private function lockForChange(User $caller, string $publicId, OrderStatus $target): Order
    {
        $order = Order::visibleTo($caller)->where('public_id', $publicId)->lockForUpdate()->first()
            ?? throw ApiException::notFound('order');

        if (! $order->status->canBecome($target)) {
            throw ApiException::invalidTransition($order->status, $target);
        }

        return $order->load('items');
    }
}
