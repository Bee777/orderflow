<?php

namespace Tests\Unit;

use App\Support\QueryDiagnostics;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PDO;
use PDOException;

final class QueryDiagnosticsTest extends TestCase
{
    /** The query has already succeeded. Failing to name its server must not undo that. */
    public function test_a_failed_server_lookup_does_not_break_the_request(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willThrowException(new PDOException('server has gone away'));
        $diagnostics = new QueryDiagnostics;

        $diagnostics->queryExecuted(new QueryExecuted('select 1', [], 1.0, new Connection($pdo, '', '', ['name' => 'replica'])));

        $response = $diagnostics->handle(new Request, fn () => new Response);
        $this->assertSame('unknown=1', $response->headers->get('X-Db-Served-By'));
    }
}
