<?php

namespace App\Reads;

use App\Enums\Consistency;
use Closure;
use Illuminate\Container\Attributes\Config;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * The only place that uses the "replica" connection.
 *
 * Laravel tries both replicas. If neither can be reached, the read falls back
 * to the primary and the result says so. Any other error is a real error and
 * is not hidden by a fallback.
 */
final readonly class ReadRouter
{
    /** Client and server codes that mean "this server cannot be reached". */
    private const UNREACHABLE = [
        2002, // cannot connect, or the host name does not resolve
        2006, // server has gone away
        2013, // connection lost during the query
        1053, // server shutdown in progress
    ];

    public function __construct(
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
            try {
                return new ReadResult($this->queryReplica($query), $consistency, fromReplica: true);
            } catch (QueryException $e) {
                if (! $this->isUnreachable($e)) {
                    throw $e;
                }

                Log::warning('No replica reachable; reading from the primary.', ['reason' => $e->getPrevious()?->getMessage()]);
            }
        }

        return new ReadResult($query('primary'), $consistency, fromReplica: false);
    }

    /**
     * A frozen server accepts the connection and then never answers, which a
     * connect timeout does not catch. PHP reads this setting when it connects,
     * so it applies to the replica and not to the open primary connection.
     *
     * @template T
     *
     * @param  Closure(string): T  $query
     * @return T
     */
    private function queryReplica(Closure $query): mixed
    {
        $default = ini_set('mysqlnd.net_read_timeout', (string) $this->replicaTimeout);

        try {
            return $query('replica');
        } finally {
            ini_set('mysqlnd.net_read_timeout', (string) $default);
        }
    }

    private function isUnreachable(QueryException $e): bool
    {
        return in_array((int) ($e->errorInfo[1] ?? $e->getCode()), self::UNREACHABLE, true);
    }
}
