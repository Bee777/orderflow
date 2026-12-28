<?php

namespace Tests\Concurrency;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Cluster;
use Tests\Support\HttpClient;
use Tests\Support\RowLock;
use Tests\Support\Scenario;

/** The other race tests rely on this gate, so it must not open by mistake. */
final class OverlapGateTest extends TestCase
{
    use Scenario;

    public function test_a_lock_that_nobody_waits_for_is_an_error_even_if_all_requests_succeed(): void
    {
        [$product, $unrelated] = [$this->product(stock: 5), $this->product(stock: 5)];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('without ever waiting for the lock');

        HttpClient::parallelBehind(RowLock::onProduct($unrelated), [$this->orderRequest($this->customer(), [$product => 1])]);
    }

    public function test_a_lock_on_a_missing_row_is_an_error(): void
    {
        $this->expectException(RuntimeException::class);

        RowLock::onProduct(999_999_999);
    }

    public function test_only_requests_behind_this_lock_are_counted(): void
    {
        [$a, $b] = [$this->product(stock: 5), $this->product(stock: 5)];
        [$lockA, $lockB] = [RowLock::onProduct($a), RowLock::onProduct($b)];
        $counts = null;

        HttpClient::parallel([$this->orderRequest($this->customer(), [$b => 1])], function () use ($lockA, $lockB, &$counts): void {
            if ($counts === null && Cluster::blockedBehind($lockB->connectionId) === 1) {
                $counts = [Cluster::blockedBehind($lockA->connectionId), Cluster::blockedBehind($lockB->connectionId)];
                $lockB->release();
            }
        });
        $lockA->release();

        $this->assertSame([0, 1], $counts);
    }
}
