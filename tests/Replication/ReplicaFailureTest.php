<?php

namespace Tests\Replication;

use App\Enums\Consistency;
use App\Reads\ReadRouter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PDOException;
use Tests\Support\AppTestCase;
use Tests\Support\Scenario;

final class ReplicaFailureTest extends AppTestCase
{
    use Scenario;

    /** Falling back would hide the mistake, and only half of the time. */
    public function test_a_misconfigured_replica_is_reported_whichever_replica_is_tried_first(): void
    {
        $customer = $this->customer();
        config(['database.connections.replica-1.password' => 'wrong', 'database.connections.replica-2.host' => 'db-replica-missing']);

        foreach (range(1, 12) as $_) {
            DB::purge('replica-1');
            DB::purge('replica-2');
            $this->getJson('/api/orders', ['Authorization' => "Bearer {$customer->token}"])->assertStatus(500);
        }
    }

    /**
     * A server that is shutting down still answers, with an error into which
     * Laravel writes the query and its values. Those must not reach the log.
     */
    public function test_the_fallback_warning_does_not_contain_query_values(): void
    {
        config(['logging.default' => 'memory', 'logging.channels.memory' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        $shutdown = new PDOException('Server shutdown in progress');
        $shutdown->errorInfo = ['08S01', 1053, 'Server shutdown in progress'];

        $result = $this->app->make(ReadRouter::class)->read(Consistency::Eventual, fn (string $connection) => $connection === 'primary'
            ? 'answered by the primary'
            : throw new QueryException($connection, 'select * from orders where user_id = ?', ['sentinel-value'], $shutdown));

        $this->assertSame(['answered by the primary', 'primary'], [$result->value, $result->meta()['source']]);

        $log = Log::getLogger();
        $this->assertInstanceOf(Logger::class, $log);
        $handler = $log->getHandlers()[0];
        $this->assertInstanceOf(TestHandler::class, $handler);
        $this->assertCount(2, $handler->getRecords(), 'One warning per replica.');
        $this->assertStringNotContainsString('sentinel-value', (string) json_encode($handler->getRecords()));
    }
}
