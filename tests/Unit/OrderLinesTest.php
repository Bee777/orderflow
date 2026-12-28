<?php

namespace Tests\Unit;

use App\Orders\OrderLines;
use PHPUnit\Framework\TestCase;

final class OrderLinesTest extends TestCase
{
    public function test_equivalent_payloads_have_the_same_fingerprint(): void
    {
        $a = OrderLines::fromItems([['product_id' => 7, 'quantity' => 2], ['product_id' => 10, 'quantity' => 1]]);
        $b = OrderLines::fromItems([['quantity' => '1', 'product_id' => '10'], ['quantity' => '2', 'product_id' => '7']]);

        $this->assertSame($a->fingerprint(), $b->fingerprint());
        $this->assertSame([7, 10], $b->productIds());
    }

    public function test_different_payloads_have_different_fingerprints(): void
    {
        $fingerprints = array_map(fn (array $items) => OrderLines::fromItems($items)->fingerprint(), [
            [['product_id' => 1, 'quantity' => 2]],
            [['product_id' => 2, 'quantity' => 1]],
            [['product_id' => 1, 'quantity' => 3]],
            [['product_id' => 12, 'quantity' => 3]],
            [['product_id' => 1, 'quantity' => 23]],
            [['product_id' => 1, 'quantity' => 2], ['product_id' => 2, 'quantity' => 1]],
        ]);

        $this->assertCount(6, array_unique($fingerprints));
    }
}
