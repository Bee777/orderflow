<?php

namespace App\Support;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The only way this application writes: one transaction on the primary, re-run
 * from the start after a deadlock or lock timeout, a bounded number of times.
 *
 * The closure may run more than once, so it must only touch the database.
 */
final readonly class PrimaryTransaction
{
    /** @param int<1, max> $attempts total tries, including the first */
    public function __construct(
        private ConcurrencyErrorDetector $errors,
        #[Config('orderflow.transaction_attempts')] private int $attempts,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function run(Closure $work): mixed
    {
        try {
            return DB::connection('primary')->transaction(fn () => $work(), $this->attempts);
        } catch (Throwable $e) {
            throw $this->errors->causedByConcurrencyError($e) ? ApiException::busy() : $e;
        }
    }
}
