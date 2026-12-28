<?php

namespace Tests\Feature;

use App\Models\IdempotencyKey;
use App\Models\StockMovement;
use Closure;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Caller;
use Tests\Support\Cluster;
use Tests\Support\Scenario;

/**
 * Acceptance A4: a failure part-way leaves nothing behind.
 *
 * The exceptions are injected with model events, so these requests run inside
 * the test process. They still use real transactions on the real primary, and
 * the results are read through a separate connection.
 */
final class AtomicityTest extends TestCase
{
    use Scenario;

    public function test_one_unavailable_item_rejects_the_whole_order(): void
    {
        [$plenty, $scarce] = [$this->product(stock: 10), $this->product(stock: 1)];

        $response = $this->placeOrder($this->customer(), [$plenty => 3, $scarce => 2]);

        $this->assertSame(409, $response->status);
        $this->assertSame([['product_id' => $scarce, 'requested' => 2, 'available' => 1]], $response->json('error.details'));
        $this->assertNothingWritten([$plenty => 10, $scarce => 1]);
        $this->receipt('atomicity-shortage', ['response' => $response->json(), 'database' => $this->databaseState([$plenty, $scarce])]);
    }

    /** @param Closure(Closure(): never): void $inject arranges for the given failure to happen */
    #[DataProvider('failurePoints')]
    public function test_an_exception_during_creation_rolls_everything_back(Closure $inject): void
    {
        [$customer, $a, $b] = [$this->customer(), $this->product(stock: 10), $this->product(stock: 10)];

        $failures = 0;
        $inject(function () use (&$failures): never {
            $failures++;

            throw new RuntimeException('Injected failure');
        });
        $this->submit($customer, [$a => 1, $b => 2])->assertStatus(500)->assertJsonPath('error.code', 'internal_error');
        $this->assertSame(1, $failures, 'The injected failure is what caused the 500.');
        $this->assertNothingWritten([$a => 10, $b => 10]);
        $this->assertSame(0, (int) Cluster::value(Cluster::PRIMARY, 'SELECT COUNT(*) FROM idempotency_keys WHERE user_id = ?', [$customer->id]));

        // The key was rolled back too, so the same request now succeeds.
        $this->refreshApplication();
        $this->submit($customer, [$a => 1, $b => 2])->assertStatus(201);
        $this->assertSame([$a => 9, $b => 8], $this->databaseState([$a, $b])['stock']);
    }

    /** @return array<string, array{Closure(Closure(): never): void}> */
    public static function failurePoints(): array
    {
        return [
            'after the first of two products was reserved' => [function (Closure $fail): void {
                $count = 0;
                StockMovement::creating(function () use (&$count, $fail): void {
                    if (++$count === 2) {
                        $fail();
                    }
                });
            }],
            'in the last step, storing the response' => [function (Closure $fail): void {
                IdempotencyKey::updating(fn () => $fail());
            }],
        ];
    }

    public function test_an_exception_during_cancellation_rolls_everything_back(): void
    {
        [$customer, $a, $b] = [$this->customer(), $this->product(stock: 10), $this->product(stock: 10)];
        $id = $this->placeOrder($customer, [$a => 1, $b => 2])->json('data.id');
        $before = $this->databaseState([$a, $b]);

        $count = 0;
        StockMovement::creating(function () use (&$count): void {
            if (++$count === 2) {
                throw new RuntimeException('Injected failure');
            }
        });

        $request = $this->request($customer, 'POST', "/api/orders/{$id}/cancel");
        $this->postJson($request->path, [], $request->headers)->assertStatus(500);

        $this->assertSame(2, $count, 'The injected failure is what caused the 500.');
        $this->assertSame(['pending' => 1], $before['orders']);
        $this->assertSame($before, $this->databaseState([$a, $b]));
    }

    /**
     * @param  array<int, int>  $quantities
     * @return TestResponse<Response>
     */
    private function submit(Caller $caller, array $quantities): TestResponse
    {
        $request = $this->orderRequest($caller, $quantities, 'key-1');

        return $this->postJson($request->path, $request->json, $request->headers);
    }

    /** @param array<int, int> $expectedStock */
    private function assertNothingWritten(array $expectedStock): void
    {
        $this->assertSame([
            'stock' => $expectedStock, 'orders' => [], 'order_items' => 0,
            'units_reserved' => 0, 'units_released' => 0, 'idempotency_keys' => 0,
        ], $this->databaseState(array_keys($expectedStock)));
    }
}
