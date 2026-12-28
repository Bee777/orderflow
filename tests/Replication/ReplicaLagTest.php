<?php

namespace Tests\Replication;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Cluster;
use Tests\Support\PausesReplication;
use Tests\Support\Scenario;

/** Acceptance A8, with replication really paused on both replicas. */
final class ReplicaLagTest extends TestCase implements PausesReplication
{
    use Scenario;

    public function test_strong_reads_stay_correct_while_replicas_lag_and_then_converge(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 5)];
        Cluster::waitForReplicas();

        Cluster::pauseReplication();
        $created = $this->placeOrder($customer, [$product => 2]);
        $id = $created->json('data.id');
        $this->assertSame(201, $created->status, 'Writes do not depend on replicas.');

        $strong = $this->httpGet($customer, "/api/orders/{$id}");
        $this->assertSame([200, $id, false], [$strong->status, $strong->json('data.id'), $strong->json('meta.may_be_stale')]);

        // Ask often enough to hit both replicas. All answers must be stale, and say so.
        $staleAnswers = [];

        for ($i = 0; $i < 40 && count($staleAnswers) < 2; $i++) {
            $list = $this->httpGet($customer, '/api/orders');
            $this->assertSame([[], true], [$list->json('data'), $list->json('meta.may_be_stale')]);

            $show = $this->httpGet($customer, "/api/orders/{$id}?consistency=eventual");
            $this->assertSame([404, true], [$show->status, $show->json('meta.may_be_stale')]);

            $stock = $this->httpGet($customer, "/api/products/{$product}");
            $this->assertSame([5, true], [$stock->json('data.stock'), $stock->json('meta.may_be_stale')]);

            $replica = array_values(array_diff(array_keys($list->servedBy()), [Cluster::PRIMARY]))[0];
            $staleAnswers[$replica] = ['list' => $list->json(), 'show' => $show->json(), 'product' => $stock->json()];
        }

        $this->assertEqualsCanonicalizing(Cluster::REPLICAS, array_keys($staleAnswers));

        $lagging = $this->clusterStatus();

        foreach (Cluster::REPLICAS as $replica) {
            $this->assertSame('No', $lagging[$replica]['sql_thread']);
            $this->assertSame(5, $this->stock($product, $replica));
        }

        Cluster::resumeReplication();
        $position = Cluster::waitForReplicas();
        $converged = $this->clusterStatus();
        $checksums = Cluster::checksums(Cluster::PRIMARY);

        foreach (Cluster::REPLICAS as $replica) {
            $this->assertSame(['Yes', $position], [$converged[$replica]['sql_thread'], $converged[$replica]['applied_gtid']]);
            $this->assertSame(3, $this->stock($product, $replica));
            $this->assertSame($checksums, Cluster::checksums($replica), "{$replica} differs from the primary.");
        }

        $afterwards = $this->httpGet($customer, '/api/orders');
        $this->assertSame([$id], array_column($afterwards->json('data'), 'id'));

        $this->receipt('replica-lag', [
            'created' => $created->json(), 'strong_read' => $strong->json(), 'stale_reads' => $staleAnswers,
            'status_while_paused' => $lagging, 'status_after_resume' => $converged,
            'eventual_read_after_resume' => $afterwards->json(), 'checksums_on_all_three_servers' => $checksums,
        ]);
    }

    /**
     * Why this project does not rely on Laravel's "sticky" option: it only
     * remembers writes made by the same request.
     */
    public function test_a_sticky_connection_does_not_protect_the_next_request(): void
    {
        $primary = config('database.connections.primary');
        config(['database.connections.sticky' => [
            ...$primary,
            'read' => ['host' => Cluster::REPLICAS],
            'write' => ['host' => $primary['host']],
            'sticky' => true,
        ]]);
        Cluster::waitForReplicas();
        Cluster::pauseReplication();

        $sku = 'T-'.bin2hex(random_bytes(8));
        $read = fn (): ?object => DB::connection('sticky')->table('products')->where('sku', $sku)->selectRaw('stock, @@hostname AS server')->first();

        DB::connection('sticky')->table('products')->insert(['sku' => $sku, 'name' => 'Synthetic product', 'price_cents' => 1, 'stock' => 1]);
        $sameRequest = $read();

        // A new PHP-FPM request starts with a new connection object.
        DB::purge('sticky');
        $nextRequest = $read();

        $this->assertSame(Cluster::PRIMARY, $sameRequest?->server);
        $this->assertNull($nextRequest, 'The next request read a lagging replica.');
        $this->receipt('sticky-limits', ['same_request' => $sameRequest, 'next_request' => $nextRequest]);
    }

    /** @return array<string, array<string, mixed>> */
    private function clusterStatus(): array
    {
        return [
            Cluster::PRIMARY => ['written_gtid' => Cluster::value(Cluster::PRIMARY, 'SELECT @@gtid_binlog_pos')],
            ...array_combine(Cluster::REPLICAS, array_map(Cluster::replicationStatus(...), Cluster::REPLICAS)),
        ];
    }
}
