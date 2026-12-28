<?php

namespace Tests\Support;

use App\Models\User;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/**
 * One traced test run: its own trace id, a handful of its own rows, and an
 * optional JSON receipt. Rows are never cleaned up, because every test only
 * looks at the rows it created. No test needs DELETE or TRUNCATE.
 */
trait Scenario
{
    protected string $trace;

    #[Before]
    protected function startScenario(): void
    {
        DisposableDatabaseGuard::approve();

        $test = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $this->nameWithDataSet()));

        $this->trace = substr(self::runId().'.'.trim($test, '-'), 0, 91).'.'.bin2hex(random_bytes(4));
    }

    /** A failed test must never leave the replicas paused for the next one. */
    #[After]
    protected function endScenario(): void
    {
        if ($this instanceof PausesReplication) {
            Cluster::resumeReplication();
            Cluster::waitForReplicas();
        }
    }

    protected function customer(): Caller
    {
        return $this->caller('customer');
    }

    protected function staff(): Caller
    {
        return $this->caller('staff');
    }

    protected function product(int $stock, int $priceCents = 1000): int
    {
        return $this->insert(
            'INSERT INTO products (sku, name, price_cents, stock, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
            ['T-'.bin2hex(random_bytes(8)), 'Synthetic product', $priceCents, $stock],
        );
    }

    protected function httpGet(Caller $caller, string $path): ApiResponse
    {
        return HttpClient::send($this->request($caller, 'GET', $path));
    }

    protected function httpPost(Caller $caller, string $path): ApiResponse
    {
        return HttpClient::send($this->request($caller, 'POST', $path));
    }

    /** @param array<int, int> $quantities product id => quantity */
    protected function placeOrder(Caller $caller, array $quantities, ?string $key = null): ApiResponse
    {
        return HttpClient::send($this->orderRequest($caller, $quantities, $key));
    }

    /** @param array<int, int> $quantities product id => quantity, sent in the given order */
    protected function orderRequest(Caller $caller, array $quantities, ?string $key = null): ApiRequest
    {
        $items = array_map(
            fn (int $id, int $quantity) => ['product_id' => $id, 'quantity' => $quantity],
            array_keys($quantities), $quantities,
        );

        return $this->request($caller, 'POST', '/api/orders', ['items' => $items], [
            'Idempotency-Key' => $key ?? bin2hex(random_bytes(16)),
        ]);
    }

    /**
     * @param  non-empty-string  $method
     * @param  array<string, string>  $headers
     */
    protected function request(Caller $caller, string $method, string $path, mixed $json = null, array $headers = []): ApiRequest
    {
        return new ApiRequest($method, $path, [
            'Authorization' => "Bearer {$caller->token}",
            'X-Trace-Id' => $this->trace,
            ...$headers,
        ], $json);
    }

    protected function stock(int $productId, string $host = Cluster::PRIMARY): int
    {
        return (int) Cluster::value($host, 'SELECT stock FROM products WHERE id = ?', [$productId]);
    }

    /**
     * What this scenario committed on the primary, read outside the app.
     *
     * @param  list<int>  $productIds
     * @return array<string, mixed>
     */
    protected function databaseState(array $productIds): array
    {
        $count = fn (string $sql): int => (int) Cluster::value(Cluster::PRIMARY, $sql, [$this->trace]);

        return [
            'stock' => array_combine($productIds, array_map($this->stock(...), $productIds)),
            'orders' => array_column(Cluster::query(Cluster::PRIMARY,
                'SELECT status, COUNT(*) AS n FROM orders WHERE trace_id = ? GROUP BY status ORDER BY status', [$this->trace]), 'n', 'status'),
            'order_items' => $count('SELECT COUNT(*) FROM order_items i JOIN orders o ON o.id = i.order_id WHERE o.trace_id = ?'),
            // By order, so that a movement written under another trace id counts too.
            'units_reserved' => $count("SELECT COALESCE(-SUM(m.quantity), 0) FROM stock_movements m JOIN orders o ON o.id = m.order_id WHERE m.type = 'reserve' AND o.trace_id = ?"),
            'units_released' => $count("SELECT COALESCE(SUM(m.quantity), 0) FROM stock_movements m JOIN orders o ON o.id = m.order_id WHERE m.type = 'release' AND o.trace_id = ?"),
            'idempotency_keys' => $count('SELECT COUNT(*) FROM idempotency_keys k JOIN orders o ON o.id = k.order_id WHERE o.trace_id = ?'),
        ];
    }

    /**
     * @param  list<ApiResponse>  $responses
     * @return array<string, int> "201" or "409 insufficient_stock" => count
     */
    protected function outcomes(array $responses): array
    {
        $outcomes = array_count_values(array_map(
            fn (ApiResponse $r) => trim($r->status.' '.$r->json('error.code')), $responses,
        ));
        ksort($outcomes);

        return $outcomes;
    }

    /** @param array<string, mixed> $evidence */
    protected function receipt(string $name, array $evidence): void
    {
        $directory = dirname(__DIR__, 2).'/receipts/'.self::runId();

        if (! is_dir($directory)) {
            mkdir($directory, recursive: true);
        }

        file_put_contents("{$directory}/{$name}.json", json_encode(
            ['trace_id' => $this->trace, 'recorded_at' => gmdate('c'), ...$evidence],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        )."\n");
    }

    /**
     * @param  list<ApiResponse>  $responses
     * @return list<array<string, mixed>>
     */
    protected function describe(array $responses): array
    {
        $start = $responses === [] ? 0.0 : $responses[0]->startedAt;

        return array_map(fn (ApiResponse $r) => [
            'status' => $r->status,
            'error' => $r->json('error.code'),
            'order' => $r->json('data.id'),
            'replayed' => $r->header('Idempotency-Replayed') ?: null,
            'transactions' => (int) $r->header('X-Db-Transactions'),
            'served_by' => $r->header('X-Db-Served-By'),
            'started_ms' => round(($r->startedAt - $start) * 1000, 1),
            'finished_ms' => round(($r->finishedAt - $start) * 1000, 1),
        ], $responses);
    }

    private function caller(string $role): Caller
    {
        $token = bin2hex(random_bytes(24));

        return new Caller($this->insert(
            'INSERT INTO users (name, role, api_token_hash, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())',
            ["Synthetic {$role}", $role, User::hashToken($token)],
        ), $token);
    }

    /** @param list<int|string> $params */
    private function insert(string $sql, array $params): int
    {
        $connection = Cluster::connectAsApp();
        $connection->prepare($sql)->execute($params);

        return (int) $connection->lastInsertId();
    }

    /** Set by bin/test, or by tests/bootstrap.php when run directly. */
    private static function runId(): string
    {
        return (string) getenv('ORDERFLOW_RUN_ID');
    }
}
