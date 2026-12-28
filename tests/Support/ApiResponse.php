<?php

namespace Tests\Support;

final readonly class ApiResponse
{
    /** @param array<string, string> $headers lower-case names */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        public float $startedAt,
        public float $finishedAt,
    ) {}

    public function json(string $path = ''): mixed
    {
        $value = json_decode($this->body, true, flags: JSON_THROW_ON_ERROR);

        foreach ($path === '' ? [] : explode('.', $path) as $key) {
            $value = $value[$key] ?? null;
        }

        return $value;
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /** @return array<string, int> server name => number of queries it answered */
    public function servedBy(): array
    {
        preg_match_all('/([\w-]+)=(\d+)/', $this->header('X-Db-Served-By'), $matches);

        return array_combine($matches[1], array_map(intval(...), $matches[2]));
    }
}
