<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PDO;
use Symfony\Component\HttpFoundation\Response;
use WeakMap;

/**
 * Local diagnostics: which server really answered each query.
 *
 * The name comes from the server itself (@@hostname), not from configuration,
 * so a misrouted query cannot be reported as correctly routed. Bindings are
 * never logged.
 */
final class QueryDiagnostics
{
    /** @var WeakMap<PDO, string> */
    private WeakMap $servers;

    /** @var array<string, int> */
    private array $queries = [];

    private int $transactions = 0;

    public function __construct()
    {
        $this->servers = new WeakMap;
    }

    public function transactionStarted(): void
    {
        $this->transactions++;
    }

    public function queryExecuted(QueryExecuted $event): void
    {
        $server = $this->serverBehind($event->connection, $event->readWriteType);
        $this->queries[$server] = ($this->queries[$server] ?? 0) + 1;

        Log::info('db.query', [
            'server' => $server,
            'connection' => $event->connectionName,
            'ms' => $event->time,
            'sql' => $event->sql,
        ]);
    }

    /** Middleware: X-Db-Served-By: db-primary=1, db-replica-2=2 */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        ksort($this->queries);
        $servedBy = array_map(fn (string $server, int $count) => "{$server}={$count}", array_keys($this->queries), $this->queries);
        $response->headers->set('X-Db-Served-By', implode(', ', $servedBy));
        $response->headers->set('X-Db-Transactions', (string) $this->transactions);

        return $response;
    }

    private function serverBehind(Connection $connection, ?string $readWriteType): string
    {
        $pdo = $readWriteType === 'read' ? $connection->getRawReadPdo() : null;
        $pdo ??= $connection->getRawPdo();

        if (! $pdo instanceof PDO) {
            return 'unknown';
        }

        if (! isset($this->servers[$pdo])) {
            $statement = $pdo->prepare('SELECT @@hostname');
            $statement->execute();
            $this->servers[$pdo] = (string) $statement->fetchColumn();
        }

        return $this->servers[$pdo];
    }
}
