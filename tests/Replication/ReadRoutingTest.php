<?php

namespace Tests\Replication;

use PHPUnit\Framework\TestCase;
use Tests\Support\Cluster;
use Tests\Support\Scenario;

/** Which server answers what, as reported by the servers themselves. */
final class ReadRoutingTest extends TestCase
{
    use Scenario;

    public function test_writes_and_strong_reads_only_touch_the_primary(): void
    {
        [$customer, $staff, $product] = [$this->customer(), $this->staff(), $this->product(stock: 5)];
        $first = $this->placeOrder($customer, [$product => 1]);
        $second = $this->placeOrder($customer, [$product => 1]);

        $responses = [
            'create' => $first,
            'show' => $this->httpGet($customer, '/api/orders/'.$first->json('data.id')),
            'list, strong' => $this->httpGet($customer, '/api/orders?consistency=strong'),
            'product, strong' => $this->httpGet($customer, "/api/products/{$product}?consistency=strong"),
            'cancel' => $this->httpPost($customer, '/api/orders/'.$first->json('data.id').'/cancel'),
            'confirm' => $this->httpPost($staff, '/api/orders/'.$second->json('data.id').'/confirm'),
        ];

        foreach ($responses as $name => $response) {
            $this->assertLessThan(300, $response->status, $name);
            $this->assertSame([Cluster::PRIMARY], array_keys($response->servedBy()), $name);
        }

        $this->receipt('routing-primary', array_map(fn ($r) => $r->header('X-Db-Served-By'), $responses));
    }

    public function test_eventual_reads_use_both_replicas_and_only_authenticate_on_the_primary(): void
    {
        $customer = $this->customer();
        $this->placeOrder($customer, [$this->product(stock: 5) => 1]);
        Cluster::waitForReplicas();

        $requests = 0;
        $servedByReplica = array_fill_keys(Cluster::REPLICAS, 0);

        // Laravel picks a host at random. Missing one 40 times has a chance of 1 in 10^12.
        while ($requests < 40 && in_array(0, $servedByReplica, true)) {
            $response = $this->httpGet($customer, '/api/orders');
            $servers = $response->servedBy();
            $requests++;

            $this->assertSame('replica', $response->json('meta.source'));
            $this->assertSame(1, $servers[Cluster::PRIMARY], 'Only the token lookup uses the primary.');

            unset($servers[Cluster::PRIMARY]);
            $this->assertCount(1, $servers, 'One request reads from one replica.');
            $servedByReplica[(string) array_key_first($servers)]++;
        }

        $this->assertNotContains(0, $servedByReplica);
        $this->receipt('routing-replicas', ['requests' => $requests, 'served_by' => $servedByReplica]);
    }
}
