<?php

namespace Tests\Concurrency;

use PHPUnit\Framework\TestCase;
use Tests\Support\ApiResponse;
use Tests\Support\Cluster;
use Tests\Support\HttpClient;
use Tests\Support\RowLock;
use Tests\Support\Scenario;

/** Acceptance A1, plus the lock-order rule for orders with several products. */
final class StockRaceTest extends TestCase
{
    use Scenario;

    private const REQUESTS = 20;

    public function test_20_blocked_requests_for_5_units(): void
    {
        $product = $this->product(stock: 5);
        $requests = array_map(fn () => $this->orderRequest($this->customer(), [$product => 1]), range(1, self::REQUESTS));

        $lock = RowLock::onProduct($product);
        $responses = HttpClient::parallelBehind($lock, $requests);

        $this->assertExactlyFiveSold($product, $responses, 'stock-race-gated', $lock->blockedAtRelease);
    }

    /** The same race without holding the lock first: natural timing. */
    public function test_20_free_running_requests_for_5_units(): void
    {
        $product = $this->product(stock: 5);
        $requests = array_map(fn () => $this->orderRequest($this->customer(), [$product => 1]), range(1, self::REQUESTS));

        $this->assertExactlyFiveSold($product, HttpClient::parallel($requests), 'stock-race-free');
    }

    public function test_orders_listing_products_in_opposite_order_do_not_deadlock(): void
    {
        [$a, $b] = [$this->product(stock: 100), $this->product(stock: 100)];
        $requests = array_map(
            fn (int $i) => $this->orderRequest($this->customer(), $i % 2 === 0 ? [$a => 1, $b => 1] : [$b => 1, $a => 1]),
            range(1, self::REQUESTS),
        );
        $deadlocksBefore = Cluster::deadlocks();

        $lock = RowLock::onProduct($a);
        $responses = HttpClient::parallelBehind($lock, $requests);

        $deadlocks = Cluster::deadlocks() - $deadlocksBefore;
        $state = $this->databaseState([$a, $b]);
        $this->receipt('opposite-order', [
            'blocked_at_release' => $lock->blockedAtRelease, 'outcomes' => $this->outcomes($responses), 'deadlocks' => $deadlocks, 'database' => $state, 'responses' => $this->describe($responses),
        ]);

        $this->assertSame(['201' => self::REQUESTS], $this->outcomes($responses));
        $this->assertSame([$a => 80, $b => 80], $state['stock']);
        $this->assertSame(0, $deadlocks);
    }

    /** Creating locks products only; cancelling locks an order, then products. */
    public function test_creating_and_cancelling_the_same_products_do_not_deadlock(): void
    {
        [$customer, $a, $b] = [$this->customer(), $this->product(stock: 50), $this->product(stock: 50)];
        $existing = array_map(fn () => $this->placeOrder($customer, [$a => 1, $b => 2])->json('data.id'), range(1, 10));
        $requests = [
            ...array_map(fn (string $id) => $this->request($customer, 'POST', "/api/orders/{$id}/cancel"), $existing),
            ...array_map(fn (int $i) => $this->orderRequest($customer, $i % 2 === 0 ? [$a => 1, $b => 1] : [$b => 1, $a => 1]), range(1, 10)),
        ];
        $deadlocksBefore = Cluster::deadlocks();

        $lock = RowLock::onProduct($a);
        $responses = HttpClient::parallelBehind($lock, $requests);

        $deadlocks = Cluster::deadlocks() - $deadlocksBefore;
        $state = $this->databaseState([$a, $b]);
        $this->receipt('create-cancel-overlap', [
            'blocked_at_release' => $lock->blockedAtRelease, 'outcomes' => $this->outcomes($responses), 'deadlocks' => $deadlocks,
            'database' => $state, 'responses' => $this->describe($responses),
        ]);

        $this->assertSame(['200' => 10, '201' => 10], $this->outcomes($responses));
        $this->assertSame(0, $deadlocks);
        $this->assertSame([
            'stock' => [$a => 40, $b => 40], 'orders' => ['cancelled' => 10, 'pending' => 10], 'order_items' => 40,
            'units_reserved' => 50, 'units_released' => 30, 'idempotency_keys' => 20,
        ], $state);
    }

    /** @param list<ApiResponse> $responses */
    private function assertExactlyFiveSold(int $product, array $responses, string $receipt, ?int $blocked = null): void
    {
        $state = $this->databaseState([$product]);
        $this->receipt($receipt, [
            'blocked_at_release' => $blocked, 'outcomes' => $this->outcomes($responses), 'database' => $state, 'responses' => $this->describe($responses),
        ]);

        $this->assertSame(['201' => 5, '409 insufficient_stock' => 15], $this->outcomes($responses));
        $this->assertSame([
            'stock' => [$product => 0], 'orders' => ['pending' => 5], 'order_items' => 5,
            'units_reserved' => 5, 'units_released' => 0, 'idempotency_keys' => 5,
        ], $state);
    }
}
