<?php

namespace Tests\Concurrency;

use PHPUnit\Framework\TestCase;
use Tests\Support\HttpClient;
use Tests\Support\RowLock;
use Tests\Support\Scenario;

/** Acceptance A5 and A6. */
final class StatusRaceTest extends TestCase
{
    use Scenario;

    public function test_20_simultaneous_cancellations_restore_stock_once(): void
    {
        [$customer, $a, $b] = [$this->customer(), $this->product(stock: 5), $this->product(stock: 5)];
        $id = $this->placeOrder($customer, [$a => 2, $b => 3])->json('data.id');
        $before = $this->databaseState([$a, $b]);

        $lock = RowLock::onOrder($id);
        $responses = HttpClient::parallelBehind($lock, array_fill(0, 20, $this->request($customer, 'POST', "/api/orders/{$id}/cancel")));

        $after = $this->databaseState([$a, $b]);
        $this->receipt('cancel-race', [
            'blocked_at_release' => $lock->blockedAtRelease, 'outcomes' => $this->outcomes($responses), 'database_before' => $before, 'database_after' => $after,
            'responses' => $this->describe($responses),
        ]);

        $this->assertSame([$a => 3, $b => 2], $before['stock']);
        $this->assertSame(['200' => 1, '409 invalid_transition' => 19], $this->outcomes($responses));
        $this->assertSame([
            'stock' => [$a => 5, $b => 5], 'orders' => ['cancelled' => 1], 'order_items' => 2,
            'units_reserved' => 5, 'units_released' => 5, 'idempotency_keys' => 1,
        ], $after);
    }

    public function test_confirm_and_cancel_racing_have_one_winner(): void
    {
        [$customer, $staff] = [$this->customer(), $this->staff()];
        $rounds = [];

        foreach (range(1, 10) as $round) {
            $product = $this->product(stock: 5);
            $id = $this->placeOrder($customer, [$product => 2])->json('data.id');

            $lock = RowLock::onOrder($id);
            $responses = HttpClient::parallelBehind($lock, array_map(
                // Alternate who is sent first, so that each side can win.
                fn (int $i) => ($i + $round) % 2 === 0
                    ? $this->request($customer, 'POST', "/api/orders/{$id}/cancel")
                    : $this->request($staff, 'POST', "/api/orders/{$id}/confirm"),
                range(1, 20),
            ));

            $status = $this->httpGet($customer, "/api/orders/{$id}")->json('data.status');
            $rounds[] = ['blocked_at_release' => $lock->blockedAtRelease, 'final_status' => $status, 'stock' => $this->stock($product), 'outcomes' => $this->outcomes($responses)];

            $this->assertSame(['200' => 1, '409 invalid_transition' => 19], $this->outcomes($responses));
            $this->assertContains($status, ['confirmed', 'cancelled']);
            $this->assertSame($status === 'cancelled' ? 5 : 3, $this->stock($product));
        }

        $this->receipt('confirm-cancel-race', ['winners' => array_count_values(array_column($rounds, 'final_status')), 'rounds' => $rounds]);
    }
}
