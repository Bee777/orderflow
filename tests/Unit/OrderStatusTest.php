<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use PHPUnit\Framework\TestCase;

final class OrderStatusTest extends TestCase
{
    public function test_only_pending_orders_can_change(): void
    {
        $allowed = [];

        foreach (OrderStatus::cases() as $from) {
            foreach (OrderStatus::cases() as $to) {
                if ($from->canBecome($to)) {
                    $allowed[] = "{$from->value} -> {$to->value}";
                }
            }
        }

        $this->assertSame(['pending -> confirmed', 'pending -> cancelled'], $allowed);
    }
}
