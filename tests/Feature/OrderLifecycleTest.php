<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ApiRequest;
use Tests\Support\ApiResponse;
use Tests\Support\Cluster;
use Tests\Support\HttpClient;
use Tests\Support\Scenario;

/** Acceptance A10: normal behaviour, validation and authorization over HTTP. */
final class OrderLifecycleTest extends TestCase
{
    use Scenario;

    public function test_create_show_list_and_cancel(): void
    {
        $customer = $this->customer();
        [$keyboard, $mouse] = [$this->product(stock: 10, priceCents: 8900), $this->product(stock: 4, priceCents: 3900)];

        $created = $this->placeOrder($customer, [$mouse => 1, $keyboard => 2]);

        $this->assertSame(201, $created->status, $created->body);
        $this->assertSame('pending', $created->json('data.status'));
        $this->assertSame(21700, $created->json('data.total_cents'));
        $this->assertSame([
            ['product_id' => $keyboard, 'quantity' => 2, 'unit_price_cents' => 8900],
            ['product_id' => $mouse, 'quantity' => 1, 'unit_price_cents' => 3900],
        ], $created->json('data.items'));

        $afterCreate = $this->databaseState([$keyboard, $mouse]);
        $this->assertSame([$keyboard => 8, $mouse => 3], $afterCreate['stock']);

        $id = $created->json('data.id');
        $shown = $this->httpGet($customer, "/api/orders/{$id}");
        $this->assertSame($created->json('data'), $shown->json('data'));
        $this->assertSame(['consistency' => 'strong', 'source' => 'primary', 'may_be_stale' => false], $shown->json('meta'));

        Cluster::waitForReplicas();
        $listed = $this->httpGet($customer, '/api/orders');
        $this->assertSame([$created->json('data')], $listed->json('data'));
        $this->assertSame('replica', $listed->json('meta.source'));
        $this->assertTrue($listed->json('meta.may_be_stale'));

        $cancelled = $this->httpPost($customer, "/api/orders/{$id}/cancel");
        $this->assertSame(200, $cancelled->status, $cancelled->body);
        $this->assertSame('cancelled', $cancelled->json('data.status'));
        $this->assertNotNull($cancelled->json('data.cancelled_at'));

        $afterCancel = $this->databaseState([$keyboard, $mouse]);
        $this->assertSame([$keyboard => 10, $mouse => 4], $afterCancel['stock']);
        $this->assertSame(['cancelled' => 1], $afterCancel['orders']);
        $this->assertSame(3, $afterCancel['units_released']);

        $this->receipt('lifecycle', [
            'create' => $created->json(), 'show' => $shown->json(), 'list' => $listed->json(), 'cancel' => $cancelled->json(),
            'database_after_create' => $afterCreate, 'database_after_cancel' => $afterCancel,
        ]);
    }

    public function test_a_confirmed_order_is_final(): void
    {
        [$customer, $staff, $product] = [$this->customer(), $this->staff(), $this->product(stock: 3)];
        $id = $this->placeOrder($customer, [$product => 2])->json('data.id');

        $this->assertSame([403, 'forbidden'], $this->failure($this->httpPost($customer, "/api/orders/{$id}/confirm")));

        $confirmed = $this->httpPost($staff, "/api/orders/{$id}/confirm");
        $this->assertSame([200, 'confirmed'], [$confirmed->status, $confirmed->json('data.status')]);

        $this->assertSame([409, 'invalid_transition'], $this->failure($this->httpPost($customer, "/api/orders/{$id}/cancel")));
        $this->assertSame([409, 'invalid_transition'], $this->failure($this->httpPost($staff, "/api/orders/{$id}/confirm")));
        $this->assertSame(1, $this->stock($product));
    }

    public function test_a_cancelled_order_is_final(): void
    {
        [$customer, $staff, $product] = [$this->customer(), $this->staff(), $this->product(stock: 3)];
        $id = $this->placeOrder($customer, [$product => 2])->json('data.id');
        $this->httpPost($customer, "/api/orders/{$id}/cancel");

        $this->assertSame([409, 'invalid_transition'], $this->failure($this->httpPost($staff, "/api/orders/{$id}/confirm")));
        $this->assertSame([409, 'invalid_transition'], $this->failure($this->httpPost($customer, "/api/orders/{$id}/cancel")));
        $this->assertSame(3, $this->stock($product));
    }

    public function test_customers_cannot_see_or_change_each_others_orders(): void
    {
        [$owner, $stranger, $staff, $product] = [$this->customer(), $this->customer(), $this->staff(), $this->product(stock: 5)];
        $id = $this->placeOrder($owner, [$product => 1])->json('data.id');
        Cluster::waitForReplicas();

        $this->assertSame([404, 'order_not_found'], $this->failure($this->httpGet($stranger, "/api/orders/{$id}")));
        $this->assertSame([404, 'order_not_found'], $this->failure($this->httpGet($stranger, "/api/orders/{$id}?consistency=eventual")));
        $this->assertSame([404, 'order_not_found'], $this->failure($this->httpPost($stranger, "/api/orders/{$id}/cancel")));
        $this->assertSame([], $this->httpGet($stranger, '/api/orders')->json('data'));

        $this->assertSame(200, $this->httpGet($staff, "/api/orders/{$id}")->status);
        $this->assertSame(['pending' => 1], $this->databaseState([$product])['orders']);
        $this->assertSame(4, $this->stock($product));
    }

    /** @param non-empty-string $method */
    #[DataProvider('protectedEndpoints')]
    public function test_every_endpoint_requires_a_valid_token(string $method, string $path): void
    {
        foreach ([[], ['Authorization' => 'Bearer wrong']] as $headers) {
            $response = HttpClient::send(new ApiRequest($method, $path, $headers));
            $this->assertSame([401, 'unauthenticated'], $this->failure($response));
        }
    }

    /** @return list<array{non-empty-string, string}> */
    public static function protectedEndpoints(): array
    {
        $order = '/api/orders/01JGAAAAAAAAAAAAAAAAAAAAAA';

        return [
            ['GET', '/api/products'], ['GET', '/api/products/1'], ['GET', '/api/orders'], ['POST', '/api/orders'],
            ['GET', $order], ['POST', "{$order}/cancel"], ['POST', "{$order}/confirm"],
        ];
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_payloads_are_rejected(mixed $payload, string $field): void
    {
        $response = HttpClient::send($this->request($this->customer(), 'POST', '/api/orders', $payload, ['Idempotency-Key' => 'k']));

        $this->assertSame([422, 'validation_failed'], $this->failure($response));
        $this->assertContains($field, array_keys($response->json('error.details')));
        $this->assertSame([], $this->databaseState([])['orders']);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidPayloads(): array
    {
        $item = fn (mixed $id, mixed $quantity) => ['items' => [['product_id' => $id, 'quantity' => $quantity]]];

        return [
            'no items' => [['other' => 1], 'items'],
            'empty items' => [['items' => []], 'items'],
            'items not a list' => [['items' => ['a' => ['product_id' => 1, 'quantity' => 1]]], 'items'],
            'too many items' => [['items' => array_map(fn (int $i) => ['product_id' => $i, 'quantity' => 1], range(1, 51))], 'items'],
            'zero quantity' => [$item(1, 0), 'items.0.quantity'],
            'negative quantity' => [$item(1, -1), 'items.0.quantity'],
            'fractional quantity' => [$item(1, 1.5), 'items.0.quantity'],
            'huge quantity' => [$item(1, 1001), 'items.0.quantity'],
            'almost an integer' => [$item(1, 1.9999999999999998), 'items.0.quantity'],
            'whole number written as a fraction' => [$item(1, 2.0), 'items.0.quantity'],
            'boolean quantity' => [$item(1, true), 'items.0.quantity'],
            'boolean product' => [$item(true, 1), 'items.0.product_id'],
            'number written as text' => [$item(1, '1'), 'items.0.quantity'],
            'text product' => [$item('abc', 1), 'items.0.product_id'],
            'unexpected field' => [['items' => [['product_id' => 1, 'quantity' => 1, 'unit_price_cents' => 1]]], 'items.0'],
            'repeated product' => [['items' => [['product_id' => 1, 'quantity' => 1], ['product_id' => 1, 'quantity' => 2]]], 'items.0.product_id'],
        ];
    }

    /** A fraction must not be rounded for one check and cut off for the next. */
    public function test_a_fractional_product_id_cannot_overwrite_another_line(): void
    {
        $product = $this->product(stock: 10);
        $items = [['product_id' => $product, 'quantity' => 5], ['product_id' => $product + 0.9999999999998, 'quantity' => 1]];

        $response = HttpClient::send($this->request($this->customer(), 'POST', '/api/orders', ['items' => $items], ['Idempotency-Key' => 'k']));

        $this->assertSame([422, 'validation_failed'], $this->failure($response));
        $this->assertSame(10, $this->stock($product));
    }

    #[DataProvider('invalidBodies')]
    public function test_only_the_json_body_can_define_an_order(string $body): void
    {
        $product = $this->product(stock: 10);
        $request = $this->request($this->customer(), 'POST', "/api/orders?items[0][product_id]={$product}&items[0][quantity]=3");

        $response = HttpClient::send(new ApiRequest($request->method, $request->path, [...$request->headers, 'Idempotency-Key' => 'k'], rawBody: $body));

        $this->assertSame([422, 'validation_failed'], $this->failure($response));
        $this->assertSame(10, $this->stock($product));
    }

    /** @return array<string, array{string}> */
    public static function invalidBodies(): array
    {
        return ['malformed' => ['{'], 'empty' => [''], 'null' => ['null'], 'number' => ['5'], 'list' => ['[]'], 'form data' => ['items[0][quantity]=1']];
    }

    #[DataProvider('invalidCursors')]
    public function test_an_invalid_cursor_is_rejected(string $cursor): void
    {
        $customer = $this->customer();

        foreach (['/api/orders', '/api/products'] as $path) {
            $response = $this->httpGet($customer, "{$path}?cursor=".rawurlencode($cursor));
            $this->assertSame([422, 'validation_failed'], $this->failure($response), $path);
        }
    }

    /** @return array<string, array{string}> */
    public static function invalidCursors(): array
    {
        $encode = fn (mixed $value) => base64_encode(json_encode($value, JSON_THROW_ON_ERROR));

        return [
            'not base64' => ['%%%'],
            'not json' => [base64_encode('garbage')],
            'no id' => [$encode(['_pointsToNextItems' => true])],
            'no direction' => [$encode(['id' => 5])],
            'id is a list' => [$encode(['id' => [1], '_pointsToNextItems' => true])],
            'id is text' => [$encode(['id' => '1 OR 1=1', '_pointsToNextItems' => true])],
            'id is negative' => [$encode(['id' => -1, '_pointsToNextItems' => true])],
            'extra column' => [$encode(['id' => 1, 'user_id' => 1, '_pointsToNextItems' => true])],
        ];
    }

    public function test_impossible_product_ids_are_simply_not_found(): void
    {
        $customer = $this->customer();

        foreach (['0', '9223372036854775807', '9223372036854775808', str_repeat('9', 100)] as $id) {
            $this->assertSame(404, $this->httpGet($customer, "/api/products/{$id}")->status, $id);
        }
    }

    public function test_an_oversized_body_gets_the_documented_error_shape(): void
    {
        $request = $this->request($this->customer(), 'POST', '/api/orders');
        $response = HttpClient::send(new ApiRequest($request->method, $request->path, $request->headers, rawBody: str_repeat('x', 70_000)));

        $this->assertSame([413, 'content_too_large'], $this->failure($response));
        $this->assertSame('application/json', $response->header('Content-Type'));
    }

    public function test_an_unknown_product_is_rejected_without_side_effects(): void
    {
        $product = $this->product(stock: 5);
        $response = $this->placeOrder($this->customer(), [$product => 1, 999_999_999 => 1]);

        $this->assertSame([422, 'unknown_product'], $this->failure($response));
        $this->assertSame([999_999_999], $response->json('error.details.product_ids'));
        $this->assertSame(5, $this->stock($product));
    }

    #[DataProvider('invalidKeys')]
    public function test_a_valid_idempotency_key_is_required(?string $key): void
    {
        $product = $this->product(stock: 5);
        $headers = $key === null ? [] : ['Idempotency-Key' => $key];
        $response = HttpClient::send($this->request($this->customer(), 'POST', '/api/orders',
            ['items' => [['product_id' => $product, 'quantity' => 1]]], $headers));

        $this->assertSame([400, 'idempotency_key_required'], $this->failure($response));
        $this->assertSame(5, $this->stock($product));
    }

    /** @return array<string, array{string|null}> */
    public static function invalidKeys(): array
    {
        return ['missing' => [null], 'spaces' => ['a b'], 'not ascii' => ['clé'], 'too long' => [str_repeat('k', 129)]];
    }

    public function test_history_is_paginated_newest_first(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 5)];
        $ids = array_map(fn () => $this->placeOrder($customer, [$product => 1])->json('data.id'), range(1, 5));
        Cluster::waitForReplicas();

        $pages = [];
        $cursor = null;

        for ($request = 1; $request <= 3; $request++) {
            $page = $this->httpGet($customer, '/api/orders?per_page=2'.($cursor === null ? '' : "&cursor={$cursor}"));
            $pages[] = array_column($page->json('data'), 'id');
            $cursor = $page->json('meta.next_cursor');
            $this->assertSame($request === 3, $cursor === null, 'Only the last page has no next cursor.');
        }

        $this->assertSame(array_chunk(array_reverse($ids), 2), $pages);
    }

    public function test_read_options_are_validated(): void
    {
        $customer = $this->customer();

        foreach (['/api/orders', '/api/products'] as $path) {
            foreach (['consistency=maybe', 'consistency[]=strong', 'per_page=101', 'per_page[]=1', 'cursor[]=x', 'cursor='] as $query) {
                $this->assertSame([422, 'validation_failed'], $this->failure($this->httpGet($customer, "{$path}?{$query}")), "{$path}?{$query}");
            }
        }
    }

    public function test_the_trace_id_is_returned_and_unsafe_ones_are_replaced(): void
    {
        $customer = $this->customer();
        $this->assertSame($this->trace, $this->httpGet($customer, '/api/orders')->header('X-Trace-Id'));

        $unsafe = HttpClient::send($this->request($customer, 'GET', '/api/orders', headers: ['X-Trace-Id' => 'bad value{}']));
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $unsafe->header('X-Trace-Id'));
    }

    /** @return array{int, mixed} */
    private function failure(ApiResponse $response): array
    {
        return [$response->status, $response->json('error.code')];
    }
}
