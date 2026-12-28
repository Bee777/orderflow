<?php

namespace App\Http\Requests;

use App\Exceptions\ApiException;
use App\Orders\OrderLines;
use Illuminate\Foundation\Http\FormRequest;

class PlaceOrderRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'items' => ['required', 'list', 'max:50'],
            'items.*' => ['required', 'array:product_id,quantity'],
            'items.*.product_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'between:1,1000'],
        ];
    }

    public function idempotencyKey(): string
    {
        $key = (string) $this->header('Idempotency-Key');

        return preg_match('/^[\x21-\x7E]{1,128}$/D', $key) === 1 ? $key : throw ApiException::idempotencyKeyRequired();
    }

    public function lines(): OrderLines
    {
        return OrderLines::fromItems($this->validated('items'));
    }
}
