<?php

namespace Tests\Outage;

use PHPUnit\Framework\TestCase;
use Tests\Support\Cluster;
use Tests\Support\Scenario;

/** Acceptance A9. bin/test has started both replica containers again. */
final class ReplicasRecoveredTest extends TestCase
{
    use Scenario;

    public function test_restarted_replicas_catch_up_and_match_the_primary(): void
    {
        $position = Cluster::waitForReplicas();
        $expected = Cluster::checksums(Cluster::PRIMARY);
        $status = [];

        foreach (Cluster::REPLICAS as $replica) {
            $status[$replica] = Cluster::replicationStatus($replica);
            $this->assertSame(['Yes', 'Yes'], [$status[$replica]['io_thread'], $status[$replica]['sql_thread']]);
            $this->assertSame($position, $status[$replica]['applied_gtid']);
            $this->assertSame($expected, Cluster::checksums($replica));
            $this->assertSame(1290, Cluster::writeError($replica), 'Still read-only after the restart.');
        }

        $this->assertSame('replica', $this->httpGet($this->customer(), '/api/orders')->json('meta.source'));
        $this->receipt('replicas-recovered', ['status' => $status, 'checksums_on_all_three_servers' => $expected]);
    }
}
