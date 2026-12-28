<?php

namespace App\Http\Controllers;

use App\Enums\Consistency;
use App\Exceptions\ApiException;
use App\Http\Requests\ReadRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Reads\ReadRouter;
use Illuminate\Http\JsonResponse;

/** Stock shown here is advisory. Creating an order checks it again, locked. */
final class ProductController
{
    public function index(ReadRequest $request, ReadRouter $reads): JsonResponse
    {
        $result = $reads->read(
            $request->consistency(default: Consistency::Eventual),
            fn (string $connection) => Product::on($connection)->orderByDesc('id')->cursorPaginate($request->perPage()),
        );

        return new JsonResponse([
            'data' => ProductResource::collection($result->value->items())->resolve(),
            'meta' => [...$result->meta(), 'next_cursor' => $result->value->nextCursor()?->encode()],
        ]);
    }

    public function show(int $product, ReadRequest $request, ReadRouter $reads): JsonResponse
    {
        $result = $reads->read(
            $request->consistency(default: Consistency::Eventual),
            fn (string $connection) => Product::on($connection)->find($product),
        );

        return new JsonResponse([
            'data' => (new ProductResource($result->value ?? throw ApiException::notFound('product', $result->meta())))->resolve(),
            'meta' => $result->meta(),
        ]);
    }
}
