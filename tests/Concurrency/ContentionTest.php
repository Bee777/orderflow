<?php

namespace Tests\Concurrency;

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\Cluster;
use Tests\Support\HttpClient;
use Tests\Support\RowLock;
use Tests\Support\Scenario;

/** Acceptance A7: deadlocks are retried, and retries end. */
final class ContentionTest extends TestCase
{
    use Scenario;

    public function test_a_real_deadlock_is_retried_and_succeeds_once(): void
    {
        [$a, $b, $ballast] = [$this->product(stock: 5), $this->product(stock: 5), $this->product(stock: 0)];
        $deadlocksBefore = Cluster::deadlocks();

        // InnoDB kills the transaction that changed less. Give the rival many
        // changes, so that the request is the victim.
        $rival = Cluster::connectAsApp();
        $rival->beginTransaction();
        $change = $rival->prepare('UPDATE products SET name = ? WHERE id = ?');

        foreach (range(1, 50) as $i) {
            $change->execute(["Synthetic ballast {$i}", $ballast]);
        }

        $lock = $rival->prepare('SELECT id FROM products WHERE id = ? FOR UPDATE');
        $lock->execute([$b]);

        // The request locks $a, then waits for $b. Taking $a now closes the cycle.
        $done = false;
        $response = HttpClient::parallel([$this->orderRequest($this->customer(), [$a => 1, $b => 1])],
            function () use ($rival, $lock, $a, &$done): void {
                if (! $done && Cluster::waitingTransactions() === 1) {
                    $lock->execute([$a]);
                    $rival->rollBack();
                    $done = true;
                }
            })[0];

        $deadlocks = Cluster::deadlocks() - $deadlocksBefore;
        $state = $this->databaseState([$a, $b]);
        $this->receipt('deadlock-retry', ['deadlocks' => $deadlocks, 'database' => $state, 'responses' => $this->describe([$response])]);

        $this->assertSame(1, $deadlocks);
        $this->assertSame(201, $response->status, $response->body);
        $this->assertSame('2', $response->header('X-Db-Transactions'));
        $this->assertSame([$a => 4, $b => 4], $state['stock']);
        $this->assertSame(['pending' => 1], $state['orders']);
    }

    /** In-process, so that the lock timeout can be zero instead of 5 x 5s. */
    public function test_permanent_contention_ends_with_a_clean_503(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 5)];
        $request = $this->orderRequest($customer, [$product => 1]);

        DB::connection('primary')->statement('SET SESSION innodb_lock_wait_timeout = 0');
        $attempts = 0;
        Event::listen(TransactionBeginning::class, function () use (&$attempts): void {
            $attempts++;
        });

        $lock = RowLock::onProduct($product);
        $response = $this->postJson($request->path, $request->json, $request->headers);
        $lock->release();

        $response->assertStatus(503)->assertHeader('Retry-After', '1')->assertJsonPath('error.code', 'busy');
        $this->assertSame(5, $attempts);
        $this->assertSame([[$product => 5], []], [$this->stockAndOrders($product)[0], $this->stockAndOrders($product)[1]]);

        // Nothing was written, so the client can retry with the same key.
        $this->postJson($request->path, $request->json, $request->headers)->assertStatus(201);
        $this->assertSame(4, $this->stock($product));
        $this->receipt('contention-503', ['attempts' => $attempts, 'response' => $response->json(), 'stock_after_retry' => $this->stock($product)]);
    }

    /** @return array{array<int, int>, array<string, int>} */
    private function stockAndOrders(int $product): array
    {
        $state = $this->databaseState([$product]);

        return [$state['stock'], $state['orders']];
    }
}
