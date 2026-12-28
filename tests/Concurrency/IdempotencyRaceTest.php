<?php

namespace Tests\Concurrency;

use PHPUnit\Framework\TestCase;
use Tests\Support\ApiResponse;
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

        $responses = HttpClient::parallelBehind(RowLock::onProduct($product), $requests);
        $conflict = $this->placeOrder($customer, [$product => 3], 'same-key');

        $state = $this->databaseState([$product]);
        $this->receipt('idempotency-race', [
            'outcomes' => $this->outcomes($responses), 'conflicting_payload' => $conflict->json(),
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

        $responses = HttpClient::parallelBehind(RowLock::onProduct($product), $requests);

        $state = $this->databaseState([$product]);
        $this->receipt('idempotency-conflict-race', [
            'outcomes' => $this->outcomes($responses), 'database' => $state, 'responses' => $this->describe($responses),
        ]);

        $this->assertSame(['201' => 10, '422 idempotency_key_reused' => 10], $this->outcomes($responses));
        $this->assertSame(['pending' => 1], $state['orders']);
        $this->assertSame(50 - $state['units_reserved'], $state['stock'][$product]);
    }
}
