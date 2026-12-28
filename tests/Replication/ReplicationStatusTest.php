<?php

namespace Tests\Replication;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Cluster;
use Tests\Support\Scenario;

final class ReplicationStatusTest extends TestCase
{
    use Scenario;

    public function test_a_replica_is_not_called_caught_up_when_the_primary_moved_on_meanwhile(): void
    {
        Cluster::waitForReplicas();

        // Commit once on the primary, right after the first replica was sampled.
        $written = false;
        DB::listen(function (QueryExecuted $event) use (&$written): void {
            if (! $written && str_contains($event->sql, '@@gtid_slave_pos')) {
                $written = true;
                $this->product(stock: 1);
            }
        });

        Artisan::call('orderflow:replication-status');

        $this->assertTrue($written);
        $this->assertMatchesRegularExpression('/db-replica-1 .*\| NO +\|/', Artisan::output());
    }
}
