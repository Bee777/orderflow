<?php

namespace App\Orders;

use App\Enums\OrderStatus;
use App\Exceptions\ApiException;
use App\Http\Resources\OrderResource;
use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\PrimaryTransaction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Creates an order exactly once per idempotency key.
 *
 * The key, order, items, stock change and stored response commit together or
 * not at all. A failed attempt therefore leaves its key unused.
 */
final readonly class PlaceOrder
{
    public function __construct(private PrimaryTransaction $transaction, private StockLedger $stock) {}

    public function handle(User $caller, string $key, OrderLines $lines, string $traceId): PlacedOrder
    {
        try {
            $body = $this->transaction->run(function () use ($caller, $key, $lines, $traceId): string {
                // Lock products before claiming the key. Duplicates then queue
                // on the product rows instead of fighting over one index entry,
                // which ends in deadlocks when the first request fails.
                $products = $this->stock->lock($lines->productIds());
                $claim = $this->claim($caller, $key, $lines);
                $this->stock->assertAvailable($products, $lines);
                $order = $this->createOrder($caller, $lines, $products, $traceId);
                $this->stock->reserve($order, $lines, $traceId);

                $body = json_encode(['data' => (new OrderResource($order))->resolve()], JSON_THROW_ON_ERROR);
                $claim->update(['order_id' => $order->id, 'response_body' => $body]);

                return $body;
            });

            return new PlacedOrder($body, replayed: false);
        } catch (IdempotencyKeyTaken) {
            return $this->replay($caller, $key, $lines);
        }
    }

    /**
     * The unique index decides who owns the key. A concurrent request for other
     * products waits here until the owner commits (and then fails) or rolls
     * back (and then takes over).
     */
    private function claim(User $caller, string $key, OrderLines $lines): IdempotencyKey
    {
        try {
            return IdempotencyKey::create([
                'user_id' => $caller->id,
                'key' => $key,
                'request_hash' => $lines->fingerprint(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new IdempotencyKeyTaken;
        }
    }

    /** @param Collection<int, Product> $products */
    private function createOrder(User $caller, OrderLines $lines, Collection $products, string $traceId): Order
    {
        $items = $products->map(fn (Product $product) => [
            'product_id' => $product->id,
            'quantity' => $lines->quantities[$product->id],
            'unit_price_cents' => $product->price_cents,
        ])->values();

        $order = Order::create([
            'public_id' => (string) Str::ulid(),
            'user_id' => $caller->id,
            'status' => OrderStatus::Pending,
            'total_cents' => $items->sum(fn (array $item) => $item['quantity'] * $item['unit_price_cents']),
            'trace_id' => $traceId,
        ]);

        $order->setRelation('items', $order->items()->createMany($items));

        return $order;
    }

    private function replay(User $caller, string $key, OrderLines $lines): PlacedOrder
    {
        // The default connection is the primary, and the owner has committed.
        $claim = IdempotencyKey::where('user_id', $caller->id)->where('key', $key)->firstOrFail();

        if (! hash_equals($claim->request_hash, $lines->fingerprint())) {
            throw ApiException::idempotencyKeyReused();
        }

        return new PlacedOrder($claim->response_body, replayed: true);
    }
}
