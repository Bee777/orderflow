<?php

namespace App\Http\Requests;

use App\Exceptions\ApiException;
use App\Orders\OrderLines;
use Illuminate\Foundation\Http\FormRequest;

class PlaceOrderRequest extends FormRequest
{
    /**
     * Only the JSON body counts. Laravel would otherwise merge in the query
     * string, and use it alone when the body is malformed.
     *
     * @return array<array-key, mixed>
     */
    public function validationData(): array
    {
        return $this->json()->all();
    }

    /**
     * The numbers are strict: without that, 1.9999999999999998 and true pass as
     * integers and are then cut down to 1.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'list', 'max:50'],
            'items.*' => ['required', 'array:product_id,quantity'],
            'items.*.product_id' => ['required', 'integer:strict', 'min:1', 'distinct:strict'],
            'items.*.quantity' => ['required', 'integer:strict', 'between:1,1000'],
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
