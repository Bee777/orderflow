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

        $responses = HttpClient::parallelBehind(RowLock::onProduct($product), $requests);

        $this->assertExactlyFiveSold($product, $responses, 'stock-race-gated');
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

        $responses = HttpClient::parallelBehind(RowLock::onProduct($a), $requests);

        $deadlocks = Cluster::deadlocks() - $deadlocksBefore;
        $state = $this->databaseState([$a, $b]);
        $this->receipt('opposite-order', [
            'outcomes' => $this->outcomes($responses), 'deadlocks' => $deadlocks, 'database' => $state, 'responses' => $this->describe($responses),
        ]);

        $this->assertSame(['201' => self::REQUESTS], $this->outcomes($responses));
        $this->assertSame([$a => 80, $b => 80], $state['stock']);
        $this->assertSame(0, $deadlocks);
    }

    /** @param list<ApiResponse> $responses */
    private function assertExactlyFiveSold(int $product, array $responses, string $receipt): void
    {
        $state = $this->databaseState([$product]);
        $this->receipt($receipt, [
            'outcomes' => $this->outcomes($responses), 'database' => $state, 'responses' => $this->describe($responses),
        ]);

        $this->assertSame(['201' => 5, '409 insufficient_stock' => 15], $this->outcomes($responses));
        $this->assertSame([
            'stock' => [$product => 0], 'orders' => ['pending' => 5], 'order_items' => 5,
            'units_reserved' => 5, 'units_released' => 0, 'idempotency_keys' => 5,
        ], $state);
    }
}
