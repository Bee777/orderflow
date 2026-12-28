<?php

namespace Tests\Replication;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\Support\ApiResponse;
use Tests\Support\AppTestCase;
use Tests\Support\Cluster;
use Tests\Support\PausesReplication;
use Tests\Support\Scenario;

/** Acceptance A8, with replication really paused on both replicas. */
final class ReplicaLagTest extends AppTestCase implements PausesReplication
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

        // A product created now must be missing on the replicas as well.
        $newProduct = $this->product(stock: 1);
        $this->assertSame(200, $this->httpGet($customer, "/api/products/{$newProduct}?consistency=strong")->status);

        // Repeat each read until both replicas have answered it. Every answer
        // must be stale, and say so.
        $reads = [
            'list' => ['/api/orders', fn (ApiResponse $r) => [$r->status, $r->json('data')], [200, []]],
            'show' => ["/api/orders/{$id}?consistency=eventual", fn (ApiResponse $r) => [$r->status, $r->json('error.code')], [404, 'order_not_found']],
            'stock' => ["/api/products/{$product}", fn (ApiResponse $r) => [$r->status, $r->json('data.stock')], [200, 5]],
            'new product' => ["/api/products/{$newProduct}", fn (ApiResponse $r) => [$r->status, $r->json('error.code')], [404, 'product_not_found']],
            'newest product' => ['/api/products?per_page=1', fn (ApiResponse $r) => [$r->status, $r->json('data')[0]['id'] < $newProduct], [200, true]],
        ];
        $staleAnswers = [];

        foreach ($reads as $name => [$path, $observe, $stale]) {
            for ($i = 0; $i < 40 && count($staleAnswers[$name] ?? []) < 2; $i++) {
                $response = $this->httpGet($customer, $path);
                $meta = array_intersect_key($response->json('meta'), ['consistency' => 1, 'source' => 1, 'may_be_stale' => 1]);

                $this->assertSame($stale, $observe($response), $name);
                $this->assertSame(['consistency' => 'eventual', 'source' => 'replica', 'may_be_stale' => true], $meta, $name);

                $replicas = array_values(array_diff(array_keys($response->servedBy()), [Cluster::PRIMARY]));
                $this->assertCount(1, $replicas, 'Otherwise the answer cannot be attributed.');
                $staleAnswers[$name][$replicas[0]] = $response->json();
            }

            $this->assertEqualsCanonicalizing(Cluster::REPLICAS, array_keys($staleAnswers[$name] ?? []), $name);
        }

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

    public function test_a_revoked_token_stops_working_while_replicas_lag(): void
    {
        $customer = $this->customer();
        Cluster::waitForReplicas();
        Cluster::pauseReplication();

        Cluster::connectAsApp()->prepare('UPDATE users SET api_token_hash = ? WHERE id = ?')
            ->execute([User::hashToken(bin2hex(random_bytes(24))), $customer->id]);

        $this->assertSame(401, $this->httpGet($customer, '/api/orders')->status);
    }

    /**
     * An order and its items are two queries. If the replica disappears between
     * them, the rest must not come from a replica that lacks the order.
     */
    public function test_losing_a_replica_mid_read_never_returns_a_partial_order(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 5)];
        [$fresh, $lagging] = Cluster::REPLICAS;
        Cluster::waitForReplicas();
        Cluster::pauseReplication([$lagging]);
        $id = $this->placeOrder($customer, [$product => 1])->json('data.id');
        Cluster::waitForReplicas([$fresh]);

        $dropped = false;
        DB::listen(function (QueryExecuted $event) use ($fresh, &$dropped): void {
            if ($dropped || $event->connectionName === 'primary' || ! str_contains($event->sql, 'from `orders`')) {
                return;
            }

            [$connection] = $event->connection->select('SELECT @@hostname AS host, CONNECTION_ID() AS id');

            if ($connection->host === $fresh) {
                Cluster::connectAsApp($fresh)->exec("KILL CONNECTION {$connection->id}");
                $dropped = true;
            }
        });

        config(['logging.default' => 'memory', 'logging.channels.memory' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);

        $drops = 0;

        for ($i = 0; $i < 60 && $drops < 8; $i++) {
            foreach (array_keys(DB::getConnections()) as $name) {
                DB::purge($name);
            }

            $dropped = false;
            $response = $this->getJson('/api/orders', ['Authorization' => "Bearer {$customer->token}"])->assertOk();
            /** @var bool $dropped */
            $drops += (int) $dropped;

            // Complete, or not there yet. Never an order without its items.
            foreach ($response->json('data') as $order) {
                $this->assertSame([$id, 1], [$order['id'], count($order['items'])]);
            }
        }

        $this->assertSame(8, $drops);

        // The warnings about it must not contain the query or its values.
        $log = Log::getLogger();
        $this->assertInstanceOf(Logger::class, $log);
        $handler = $log->getHandlers()[0];
        $this->assertInstanceOf(TestHandler::class, $handler);
        $this->assertCount(8, $handler->getRecords());
        $this->assertStringNotContainsString('select', (string) json_encode($handler->getRecords()));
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
