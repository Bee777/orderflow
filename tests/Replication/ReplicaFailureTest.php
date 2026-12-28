<?php

namespace Tests\Replication;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Scenario;

final class ReplicaFailureTest extends TestCase
{
    use Scenario;

    /** Falling back would hide the mistake, and only half of the time. */
    public function test_a_misconfigured_replica_is_reported_whichever_replica_is_tried_first(): void
    {
        $customer = $this->customer();
        config(['database.connections.replica-1.password' => 'wrong', 'database.connections.replica-2.host' => 'db-replica-missing']);

        foreach (range(1, 12) as $_) {
            DB::purge('replica-1');
            DB::purge('replica-2');
            $this->getJson('/api/orders', ['Authorization' => "Bearer {$customer->token}"])->assertStatus(500);
        }
    }
}
