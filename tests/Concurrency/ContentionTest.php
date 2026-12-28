<?php

namespace Tests\Concurrency;

use App\Models\StockMovement;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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
        $rivalId = Cluster::connectionId($rival);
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
            function () use ($rival, $rivalId, $lock, $a, &$done): void {
                if (! $done && Cluster::blockedBehind($rivalId) === 1) {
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
        $attemptsUntil503 = $attempts;

        $response->assertStatus(503)->assertHeader('Retry-After', '1')->assertJsonPath('error.code', 'busy');
        $this->assertSame(5, $attemptsUntil503);
        $state = $this->databaseState([$product]);
        $this->assertSame([[$product => 5], []], [$state['stock'], $state['orders']]);

        // Nothing was written, so the client can retry with the same key.
        $this->postJson($request->path, $request->json, $request->headers)->assertStatus(201);
        $this->assertSame(4, $this->stock($product));
        $this->receipt('contention-503', ['attempts' => $attemptsUntil503, 'response' => $response->json(), 'stock_after_retry' => $this->stock($product)]);
    }

    /** The other two writes give up just as cleanly. */
    #[DataProvider('statusChanges')]
    public function test_a_status_change_that_never_gets_the_lock_ends_with_503(string $action, string $finalStatus): void
    {
        [$customer, $staff, $product] = [$this->customer(), $this->staff(), $this->product(stock: 5)];
        $id = $this->placeOrder($customer, [$product => 1])->json('data.id');
        $request = $this->request($staff, 'POST', "/api/orders/{$id}/{$action}");
        $before = $this->databaseState([$product]);

        DB::connection('primary')->statement('SET SESSION innodb_lock_wait_timeout = 0');
        $attempts = 0;
        Event::listen(TransactionBeginning::class, function () use (&$attempts): void {
            $attempts++;
        });

        $lock = RowLock::onOrder($id);
        $this->postJson($request->path, [], $request->headers)->assertStatus(503)->assertJsonPath('error.code', 'busy');
        $lock->release();

        $this->assertSame(5, $attempts);
        $this->assertSame($before, $this->databaseState([$product]));

        $this->postJson($request->path, [], $request->headers)->assertOk()->assertJsonPath('data.status', $finalStatus);
    }

    /** @return list<array{string, string}> */
    public static function statusChanges(): array
    {
        return [['cancel', 'cancelled'], ['confirm', 'confirmed']];
    }

    /**
     * The real deadlock above hits before anything but locks exists. Here the
     * order and one reservation are already written when the attempt fails.
     */
    public function test_a_retry_after_partial_work_commits_the_order_once(): void
    {
        [$customer, $a, $b] = [$this->customer(), $this->product(stock: 5), $this->product(stock: 5)];
        $request = $this->orderRequest($customer, [$a => 1, $b => 1]);

        $movements = 0;
        StockMovement::creating(function () use (&$movements): void {
            if (++$movements === 2) {
                throw new RuntimeException('Deadlock found when trying to get lock (simulated)');
            }
        });

        $response = $this->postJson($request->path, $request->json, $request->headers)->assertStatus(201);

        $this->assertSame(4, $movements, 'Two in the failed attempt, two in the next.');
        $this->assertSame([
            'stock' => [$a => 4, $b => 4], 'orders' => ['pending' => 1], 'order_items' => 2,
            'units_reserved' => 2, 'units_released' => 0, 'idempotency_keys' => 1,
        ], $this->databaseState([$a, $b]));
        $this->assertSame(200, $this->httpGet($customer, '/api/orders/'.$response->json('data.id'))->status);
    }
}
