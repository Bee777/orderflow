<?php

namespace Tests\Outage;

use PHPUnit\Framework\TestCase;
use Tests\Support\Cluster;
use Tests\Support\Scenario;

/** Acceptance A9. bin/test has stopped the db-replica-2 container. */
final class OneReplicaDownTest extends TestCase
{
    use Scenario;

    public function test_the_remaining_replica_serves_all_eventual_reads(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 5)];
        $created = $this->placeOrder($customer, [$product => 1]);
        $this->assertSame(201, $created->status);

        $reads = [];

        foreach (range(1, 12) as $_) {
            $response = $this->httpGet($customer, '/api/orders');
            $this->assertSame([200, 'replica'], [$response->status, $response->json('meta.source')]);
            $this->assertSame([Cluster::PRIMARY, 'db-replica-1'], array_keys($response->servedBy()));
            $reads[] = $response;
        }

        $cancelled = $this->httpPost($customer, '/api/orders/'.$created->json('data.id').'/cancel');
        $this->assertSame(200, $cancelled->status);
        $this->assertSame(5, $this->stock($product));
        $this->receipt('one-replica-down', ['create' => $created->status, 'cancel' => $cancelled->status, 'reads' => $this->describe($reads)]);
    }
}
