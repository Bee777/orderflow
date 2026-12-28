<?php

namespace App\Exceptions;

use App\Enums\OrderStatus;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** An expected failure with a stable error code for the client. */
final class ApiException extends RuntimeException implements ShouldntReport
{
    /**
     * @param  array<array-key, mixed>  $details
     * @param  array<string, mixed>  $meta
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly array $meta = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function unauthenticated(): self
    {
        return new self(401, 'unauthenticated', 'A valid bearer token is required.', headers: ['WWW-Authenticate' => 'Bearer']);
    }

    public static function staffOnly(): self
    {
        return new self(403, 'forbidden', 'Only staff can do this.');
    }

    /** @param array<string, mixed> $meta how the read was served: a stale replica can cause a 404 */
    public static function notFound(string $what, array $meta = []): self
    {
        return new self(404, "{$what}_not_found", "No such {$what}.", meta: $meta);
    }

    /** @param array<string, list<string>> $errors */
    public static function validationFailed(array $errors): self
    {
        return new self(422, 'validation_failed', 'The request is invalid.', $errors);
    }

    /** @param list<int> $productIds */
    public static function unknownProducts(array $productIds): self
    {
        return new self(422, 'unknown_product', 'Some products do not exist.', ['product_ids' => $productIds]);
    }

    /** @param list<array{product_id: int, requested: int, available: int}> $shortages */
    public static function insufficientStock(array $shortages): self
    {
        return new self(409, 'insufficient_stock', 'Not enough stock. Nothing was reserved.', $shortages);
    }

    public static function invalidTransition(OrderStatus $from, OrderStatus $to): self
    {
        return new self(409, 'invalid_transition', "A {$from->value} order cannot become {$to->value}.", [
            'current_status' => $from->value,
        ]);
    }

    public static function idempotencyKeyRequired(): self
    {
        return new self(400, 'idempotency_key_required', 'Send an Idempotency-Key header of 1 to 128 printable ASCII characters, without spaces.');
    }

    public static function idempotencyKeyReused(): self
    {
        return new self(422, 'idempotency_key_reused', 'This Idempotency-Key was already used with a different payload.');
    }

    /** Nothing was written, so the same request is safe to send again. */
    public static function busy(): self
    {
        return new self(503, 'busy', 'Too much contention. Nothing was changed; retry with the same Idempotency-Key.', headers: ['Retry-After' => '1']);
    }

    /** Routing errors such as 404 and 405. */
    public static function http(HttpExceptionInterface $e): self
    {
        $text = Response::$statusTexts[$e->getStatusCode()] ?? 'HTTP error';

        return new self($e->getStatusCode(), Str::snake(strtolower($text)), "{$text}.", headers: $e->getHeaders());
    }

    /** Hides the cause from the client. The original exception is still logged. */
    public static function internal(): self
    {
        return new self(500, 'internal_error', 'Something went wrong on our side.');
    }

    public function render(): JsonResponse
    {
        $body = ['error' => ['code' => $this->errorCode, 'message' => $this->getMessage()]];

        if ($this->details !== []) {
            $body['error']['details'] = $this->details;
        }

        if ($this->meta !== []) {
            $body['meta'] = $this->meta;
        }

        return new JsonResponse($body, $this->status, $this->headers);
    }
}
