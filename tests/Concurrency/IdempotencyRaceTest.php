<?php

namespace Tests\Concurrency;

use PHPUnit\Framework\TestCase;
use Tests\Support\ApiResponse;
use Tests\Support\Cluster;
use Tests\Support\HttpClient;
use Tests\Support\RowLock;
use Tests\Support\Scenario;

/** Acceptance A2 and A3 under concurrency. */
final class IdempotencyRaceTest extends TestCase
{
    use Scenario;

    public function test_20_identical_requests_create_one_order(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 50)];
        $requests = array_fill(0, 20, $this->orderRequest($customer, [$product => 2], 'same-key'));

        $lock = RowLock::onProduct($product);
        $responses = HttpClient::parallelBehind($lock, $requests);
        $conflict = $this->placeOrder($customer, [$product => 3], 'same-key');

        $state = $this->databaseState([$product]);
        $this->receipt('idempotency-race', [
            'blocked_at_release' => $lock->blockedAtRelease, 'outcomes' => $this->outcomes($responses), 'conflicting_payload' => $conflict->json(),
            'database' => $state, 'responses' => $this->describe($responses),
        ]);

        $this->assertSame(['201' => 20], $this->outcomes($responses));
        $this->assertCount(1, array_unique(array_map(fn (ApiResponse $r) => $r->body, $responses)));
        $this->assertCount(1, array_filter($responses, fn (ApiResponse $r) => $r->header('Idempotency-Replayed') === 'false'));
        $this->assertSame([422, 'idempotency_key_reused'], [$conflict->status, $conflict->json('error.code')]);
        $this->assertSame([
            'stock' => [$product => 48], 'orders' => ['pending' => 1], 'order_items' => 1,
            'units_reserved' => 2, 'units_released' => 0, 'idempotency_keys' => 1,
        ], $state);
    }

    public function test_two_payloads_racing_for_one_key_create_one_order(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 50)];
        $requests = array_map(fn (int $i) => $this->orderRequest($customer, [$product => 1 + $i % 2], 'same-key'), range(1, 20));

        $lock = RowLock::onProduct($product);
        $responses = HttpClient::parallelBehind($lock, $requests);

        $state = $this->databaseState([$product]);
        $this->receipt('idempotency-conflict-race', [
            'blocked_at_release' => $lock->blockedAtRelease, 'outcomes' => $this->outcomes($responses), 'database' => $state, 'responses' => $this->describe($responses),
        ]);

        $this->assertSame(['201' => 10, '422 idempotency_key_reused' => 10], $this->outcomes($responses));
        $this->assertSame(['pending' => 1], $state['orders']);
        $this->assertSame(50 - $state['units_reserved'], $state['stock'][$product]);
    }

    /**
     * No product row is shared here, so only the unique index can decide. The
     * requests are held at the caller's row, which the key insert references.
     */
    public function test_20_different_products_racing_for_one_key_create_one_order(): void
    {
        $customer = $this->customer();
        $products = array_map(fn () => $this->product(stock: 5), range(1, 20));
        $requests = array_map(fn (int $product) => $this->orderRequest($customer, [$product => 1], 'same-key'), $products);

        $lock = RowLock::onUser($customer->id);
        $responses = HttpClient::parallelBehind($lock, $requests);

        $state = $this->databaseState($products);
        $this->receipt('idempotency-index-race', [
            'blocked_at_release' => $lock->blockedAtRelease, 'outcomes' => $this->outcomes($responses),
            'database' => $state, 'responses' => $this->describe($responses),
        ]);

        $this->assertSame(['201' => 1, '422 idempotency_key_reused' => 19], $this->outcomes($responses));
        $this->assertSame([['pending' => 1], 1, 1], [$state['orders'], $state['units_reserved'], $state['idempotency_keys']]);
        $this->assertSame(99, array_sum($state['stock']));
    }

    /**
     * The first request fails and rolls back while 19 duplicates wait. Each
     * must get the real reason, not a 503 caused by the others.
     */
    public function test_20_identical_requests_that_cannot_be_fulfilled_write_nothing(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 1)];
        $requests = array_fill(0, 20, $this->orderRequest($customer, [$product => 2], 'same-key'));
        $deadlocksBefore = Cluster::deadlocks();

        $lock = RowLock::onProduct($product);
        $responses = HttpClient::parallelBehind($lock, $requests);

        $deadlocks = Cluster::deadlocks() - $deadlocksBefore;
        $state = $this->databaseState([$product]);
        $this->receipt('idempotency-failure-race', [
            'blocked_at_release' => $lock->blockedAtRelease, 'outcomes' => $this->outcomes($responses), 'deadlocks' => $deadlocks,
            'database' => $state, 'responses' => $this->describe($responses),
        ]);

        $this->assertSame(['409 insufficient_stock' => 20], $this->outcomes($responses));
        $this->assertSame(0, $deadlocks);
        $this->assertSame([[$product => 1], [], 0], [$state['stock'], $state['orders'], $state['idempotency_keys']]);

        // The key is still free for a request that can be fulfilled.
        $this->assertSame(201, $this->placeOrder($customer, [$product => 1], 'same-key')->status);
    }
}
