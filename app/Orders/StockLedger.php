<?php

namespace App\Orders;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

/**
 * Every stock change goes through here, inside the caller's transaction.
 *
 * Products are always locked in ascending id order, so two transactions that
 * need the same products queue up instead of deadlocking.
 */
final readonly class StockLedger
{
    /**
     * Lock the products that exist and read their current price and stock.
     *
     * @param  array<int, int>  $productIds
     * @return Collection<int, Product> keyed by product id
     */
    public function lock(array $productIds): Collection
    {
        // Scan the primary key, so locks are taken in id order and only on
        // these rows, whatever plan the optimizer would prefer.
        return Product::query()
            ->forceIndex('PRIMARY')
            ->whereKey($productIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  Collection<int, Product>  $products  locked by lock()
     *
     * @throws ApiException when any line cannot be fulfilled
     */
    public function assertAvailable(Collection $products, OrderLines $lines): void
    {
        $unknown = array_diff($lines->productIds(), $products->modelKeys());

        if ($unknown !== []) {
            throw ApiException::unknownProducts(array_values($unknown));
        }

        $shortages = [];

        foreach ($products as $product) {
            $requested = $lines->quantities[$product->id];

            if ($product->stock < $requested) {
                $shortages[] = ['product_id' => $product->id, 'requested' => $requested, 'available' => $product->stock];
            }
        }

        if ($shortages !== []) {
            throw ApiException::insufficientStock($shortages);
        }
    }

    /** Take stock for the order. The products must already be locked. */
    public function reserve(Order $order, OrderLines $lines, string $traceId): void
    {
        foreach ($lines->quantities as $productId => $quantity) {
            // The lock already guarantees this. The condition keeps it true
            // even if a future caller forgets to lock.
            $updated = Product::whereKey($productId)->where('stock', '>=', $quantity)->decrement('stock', $quantity);

            if ($updated !== 1) {
                throw new LogicException("Stock of product {$productId} changed while it was locked.");
            }

            $this->record($order, $productId, StockMovement::RESERVE, -$quantity, $traceId);
        }
    }

    /** Give back the order's stock. The unique movement makes a second call fail. */
    public function release(Order $order, string $traceId): void
    {
        $quantities = $order->items->pluck('quantity', 'product_id');

        $this->lock($quantities->keys()->all());

        foreach ($quantities as $productId => $quantity) {
            Product::whereKey($productId)->increment('stock', $quantity);
            $this->record($order, $productId, StockMovement::RELEASE, $quantity, $traceId);
        }
    }

    private function record(Order $order, int $productId, string $type, int $quantity, string $traceId): void
    {
        StockMovement::create([
            'order_id' => $order->id,
            'product_id' => $productId,
            'type' => $type,
            'quantity' => $quantity,
            'trace_id' => $traceId,
        ]);
    }
}
