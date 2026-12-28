<?php

namespace Tests\Outage;

use PHPUnit\Framework\TestCase;
use Tests\Support\Cluster;
use Tests\Support\Scenario;

/** Acceptance A9. bin/test has stopped both replica containers. */
final class AllReplicasDownTest extends TestCase
{
    use Scenario;

    public function test_writes_work_and_eventual_reads_fall_back_to_the_primary_openly(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 5)];

        $created = $this->placeOrder($customer, [$product => 2]);
        $this->assertSame(201, $created->status);

        $list = $this->httpGet($customer, '/api/orders');
        $this->assertSame([$created->json('data.id')], array_column($list->json('data'), 'id'));
        $this->assertSame('eventual', $list->json('meta.consistency'));
        $this->assertSame('primary', $list->json('meta.source'));
        $this->assertFalse($list->json('meta.may_be_stale'));
        $this->assertSame([Cluster::PRIMARY], array_keys($list->servedBy()));

        $cancelled = $this->httpPost($customer, '/api/orders/'.$created->json('data.id').'/cancel');
        $this->assertSame(200, $cancelled->status);
        $this->assertSame(5, $this->stock($product));

        $this->receipt('all-replicas-down', [
            'create' => $created->status, 'list' => $list->json(), 'cancel' => $cancelled->status,
            'database' => $this->databaseState([$product]), 'responses' => $this->describe([$created, $list, $cancelled]),
        ]);
    }
}
