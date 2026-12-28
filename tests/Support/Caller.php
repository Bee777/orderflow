<?php

namespace Tests\Support;

final readonly class Caller
{
    public function __construct(public int $id, public string $token) {}
}
