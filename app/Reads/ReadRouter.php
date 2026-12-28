<?php

namespace App\Reads;

use App\Enums\Consistency;
use Closure;
use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * The only place that uses the replica connections.
 *
 * Tries the replicas in random order. If none can be reached, the read falls
 * back to the primary and the result says so. Any other error is a real error
 * and is not hidden by a fallback.
 */
final readonly class ReadRouter
{
    /** Client and server codes that mean "this server cannot be reached". */
    private const UNREACHABLE = [
        2002, // cannot connect, or the host name does not resolve
        2006, // server has gone away
        2013, // connection lost during the query
        1053, // server shutdown in progress
        1927, // connection was killed
    ];

    /** @param list<string> $replicas connection names */
    public function __construct(
        #[Config('database.replicas')] private array $replicas,
        #[Config('orderflow.replica_timeout_seconds')] private int $replicaTimeout,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(string): T  $query  receives the connection name to use
     * @return ReadResult<T>
     */
    public function read(Consistency $consistency, Closure $query): ReadResult
    {
        if ($consistency === Consistency::Eventual) {
            foreach (Arr::shuffle($this->replicas) as $replica) {
                try {
                    return new ReadResult($this->queryReplica($replica, $query), $consistency, fromReplica: true);
                } catch (PDOException $e) {
                    if (! $this->isUnreachable($e)) {
                        throw $e;
                    }

                    // Not the message: Laravel puts the query's values into it.
                    Log::warning('Replica unreachable; trying the next server.', ['connection' => $replica, 'error' => $this->errorCode($e)]);
                }
            }
        }

        return new ReadResult($query('primary'), $consistency, fromReplica: false);
    }

    /**
     * Run the whole read on one replica, or fail.
     *
     * Outside a transaction, Laravel replaces a lost connection and repeats
     * only the last query. An order could then come from one replica and its
     * missing items from another that lags behind.
     *
     * A frozen server accepts the connection and then never answers, which a
     * connect timeout does not catch. PHP reads the read timeout when it
     * connects, so it applies here and not to the open primary connection.
     *
     * @template T
     *
     * @param  Closure(string): T  $query
     * @return T
     */
    private function queryReplica(string $replica, Closure $query): mixed
    {
        $default = ini_set('mysqlnd.net_read_timeout', (string) $this->replicaTimeout);

        try {
            $connection = DB::connection($replica);
            $connection->getPdo();

            return $connection->transaction(fn () => $query($replica));
        } finally {
            ini_set('mysqlnd.net_read_timeout', (string) $default);
        }
    }

    private function isUnreachable(PDOException $e): bool
    {
        return in_array($this->errorCode($e), self::UNREACHABLE, true);
    }

    private function errorCode(PDOException $e): int
    {
        return (int) ($e->errorInfo[1] ?? $e->getCode());
    }
}
