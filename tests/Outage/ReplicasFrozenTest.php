<?php

namespace Tests\Outage;

use PHPUnit\Framework\TestCase;
use Tests\Support\HttpClient;
use Tests\Support\Scenario;

/**
 * Acceptance A9. bin/test has paused both replica containers: they accept
 * connections but never answer, so nothing fails until a timeout fires.
 */
final class ReplicasFrozenTest extends TestCase
{
    use Scenario;

    public function test_writes_are_unaffected_and_eventual_reads_still_reach_the_primary(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 5)];

        $created = $this->placeOrder($customer, [$product => 2]);
        $this->assertSame(201, $created->status);
        $this->assertLessThan(2.0, $created->finishedAt - $created->startedAt, 'Writes never wait for a replica.');

        $reads = HttpClient::parallel(array_fill(0, 6, $this->request($customer, 'GET', '/api/orders')));

        foreach ($reads as $read) {
            $this->assertSame(200, $read->status);
            $this->assertSame([$created->json('data.id')], array_column($read->json('data'), 'id'));
            $this->assertSame(['primary', false], [$read->json('meta.source'), $read->json('meta.may_be_stale')]);
            // 2 replicas x 2 tries by the connector x 2 tries by the connection x 1s.
            $this->assertLessThan(10.0, $read->finishedAt - $read->startedAt);
        }

        $this->receipt('replicas-frozen', ['responses' => $this->describe([$created, ...$reads])]);
    }
}
