<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use Tests\Support\Scenario;

/** Acceptance A3, one request at a time. The races are in tests/Concurrency. */
final class IdempotencyTest extends TestCase
{
    use Scenario;

    public function test_an_equivalent_payload_returns_the_original_response(): void
    {
        [$customer, $a, $b] = [$this->customer(), $this->product(stock: 5), $this->product(stock: 5)];

        $first = $this->placeOrder($customer, [$a => 1, $b => 2], 'key-1');
        $this->httpPost($customer, '/api/orders/'.$first->json('data.id').'/cancel');
        $replay = $this->placeOrder($customer, [$b => 2, $a => 1], 'key-1');

        // The original result, even though the order has changed since.
        $this->assertSame([201, 'false'], [$first->status, $first->header('Idempotency-Replayed')]);
        $this->assertSame([201, 'true'], [$replay->status, $replay->header('Idempotency-Replayed')]);
        $this->assertSame($first->body, $replay->body);
        $this->assertSame(['cancelled' => 1], $this->databaseState([$a, $b])['orders']);
    }

    public function test_a_replay_works_after_the_last_unit_was_sold(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 1)];

        $first = $this->placeOrder($customer, [$product => 1], 'key-1');
        $this->assertSame(0, $this->stock($product));
        $replay = $this->placeOrder($customer, [$product => 1], 'key-1');

        $this->assertSame([201, $first->body], [$replay->status, $replay->body]);
        $this->assertSame(0, $this->stock($product));
    }

    public function test_a_conflicting_payload_is_rejected_and_changes_nothing(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 5)];

        $this->placeOrder($customer, [$product => 1], 'key-1');
        $before = $this->databaseState([$product]);
        $conflict = $this->placeOrder($customer, [$product => 2], 'key-1');

        $this->assertSame([422, 'idempotency_key_reused'], [$conflict->status, $conflict->json('error.code')]);
        $this->assertSame($before, $this->databaseState([$product]));
        $this->assertSame([$product => 4], $before['stock']);
    }

    public function test_keys_belong_to_one_caller_and_are_case_sensitive(): void
    {
        [$alice, $bob, $product] = [$this->customer(), $this->customer(), $this->product(stock: 5)];

        $ids = [
            $this->placeOrder($alice, [$product => 1], 'key-a')->json('data.id'),
            $this->placeOrder($bob, [$product => 1], 'key-a')->json('data.id'),
            $this->placeOrder($alice, [$product => 1], 'KEY-A')->json('data.id'),
        ];

        $this->assertCount(3, array_unique($ids));
        $this->assertSame(2, $this->stock($product));
    }

    public function test_a_failed_attempt_does_not_use_up_the_key(): void
    {
        [$customer, $scarce, $other] = [$this->customer(), $this->product(stock: 1), $this->product(stock: 9)];

        $this->assertSame(409, $this->placeOrder($customer, [$scarce => 2], 'key-1')->status);
        $this->assertSame(201, $this->placeOrder($customer, [$other => 1], 'key-1')->status);
    }
}
