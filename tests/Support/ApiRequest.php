<?php

namespace Tests\Support;

final readonly class ApiRequest
{
    /**
     * @param  non-empty-string  $method
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $headers = [],
        public mixed $json = null,
    ) {}
}
