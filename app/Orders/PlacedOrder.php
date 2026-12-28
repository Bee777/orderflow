<?php

namespace App\Orders;

final readonly class PlacedOrder
{
    /** @param string $responseBody the JSON returned the first time, byte for byte */
    public function __construct(public string $responseBody, public bool $replayed) {}
}
