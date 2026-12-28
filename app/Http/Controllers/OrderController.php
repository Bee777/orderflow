<?php

namespace App\Http\Controllers;

use App\Enums\Consistency;
use App\Exceptions\ApiException;
use App\Http\Middleware\AssignTraceId;
use App\Http\Requests\PlaceOrderRequest;
use App\Http\Requests\ReadRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\User;
use App\Orders\ChangeOrderStatus;
use App\Orders\PlaceOrder;
use App\Reads\ReadRouter;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OrderController
{
    /** History: eventually consistent unless the caller asks otherwise. */
    public function index(ReadRequest $request, ReadRouter $reads, #[CurrentUser] User $caller): JsonResponse
    {
        $result = $reads->read(
            $request->consistency(default: Consistency::Eventual),
            fn (string $connection) => Order::on($connection)->visibleTo($caller)->with('items')
                ->orderByDesc('id')->cursorPaginate($request->perPage()),
        );

        return new JsonResponse([
            'data' => OrderResource::collection($result->value->items())->resolve(),
            'meta' => [...$result->meta(), 'next_cursor' => $result->value->nextCursor()?->encode()],
        ]);
    }

    /** One order: read from the primary, so it is visible right after creation. */
    public function show(string $order, ReadRequest $request, ReadRouter $reads, #[CurrentUser] User $caller): JsonResponse
    {
        $result = $reads->read(
            $request->consistency(default: Consistency::Strong),
            fn (string $connection) => Order::on($connection)->visibleTo($caller)->with('items')
                ->where('public_id', $order)->first(),
        );

        return new JsonResponse([
            'data' => (new OrderResource($result->value ?? throw ApiException::notFound('order', $result->meta())))->resolve(),
            'meta' => $result->meta(),
        ]);
    }

    public function store(PlaceOrderRequest $request, PlaceOrder $placeOrder, #[CurrentUser] User $caller): JsonResponse
    {
        $placed = $placeOrder->handle($caller, $request->idempotencyKey(), $request->lines(), AssignTraceId::from($request));

        return JsonResponse::fromJsonString($placed->responseBody, 201, [
            'Idempotency-Replayed' => $placed->replayed ? 'true' : 'false',
        ]);
    }

    public function cancel(string $order, Request $request, ChangeOrderStatus $change, #[CurrentUser] User $caller): JsonResponse
    {
        $cancelled = $change->cancel($caller, $order, AssignTraceId::from($request));

        return new JsonResponse(['data' => (new OrderResource($cancelled))->resolve()]);
    }

    public function confirm(string $order, ChangeOrderStatus $change, #[CurrentUser] User $caller): JsonResponse
    {
        return new JsonResponse(['data' => (new OrderResource($change->confirm($caller, $order)))->resolve()]);
    }
}
