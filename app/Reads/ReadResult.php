<?php

namespace App\Reads;

use App\Enums\Consistency;

/** @template T */
final readonly class ReadResult
{
    /** @param T $value */
    public function __construct(
        public mixed $value,
        private Consistency $consistency,
        private bool $fromReplica,
    ) {}

    /** @return array{consistency: string, source: string, may_be_stale: bool} */
    public function meta(): array
    {
        return [
            'consistency' => $this->consistency->value,
            'source' => $this->fromReplica ? 'replica' : 'primary',
            'may_be_stale' => $this->fromReplica,
        ];
    }
}
