<?php

namespace Tests\Support;

use CurlHandle;
use RuntimeException;

/** Sends real HTTP requests to nginx, one at a time or truly in parallel. */
final class HttpClient
{
    /** Below innodb_lock_wait_timeout (5s), so no request can give up early. */
    private const ALL_BLOCKED_WITHIN_SECONDS = 4.0;

    public static function send(ApiRequest $request): ApiResponse
    {
        return self::parallel([$request])[0];
    }

    /**
     * Start every request at once, wait until the primary reports that all of
     * them are blocked behind the given lock, then release it. This proves the
     * requests overlapped inside their transactions. Anything less is an error,
     * whatever the responses say.
     *
     * @param  list<ApiRequest>  $requests
     * @return list<ApiResponse>
     */
    public static function parallelBehind(RowLock $lock, array $requests): array
    {
        $deadline = microtime(true) + self::ALL_BLOCKED_WITHIN_SECONDS;
        $expected = count($requests);

        try {
            $responses = self::parallel($requests, function () use ($lock, $expected, $deadline): void {
                if ($lock->blockedAtRelease !== null) {
                    return;
                }

                $blocked = Cluster::blockedBehind($lock->connectionId);

                if ($blocked === $expected) {
                    $lock->blockedAtRelease = $blocked;
                    $lock->release();
                } elseif (microtime(true) > $deadline) {
                    throw new RuntimeException("Only {$blocked} of {$expected} requests were blocked at the same time.");
                }
            });
        } finally {
            $lock->release();
        }

        if ($lock->blockedAtRelease === null) {
            throw new RuntimeException('The requests finished without ever waiting for the lock.');
        }

        return $responses;
    }

    /**
     * @param  list<ApiRequest>  $requests
     * @param  (callable(): void)|null  $whileRunning
     * @return list<ApiResponse> in request order
     */
    public static function parallel(array $requests, ?callable $whileRunning = null): array
    {
        $multi = curl_multi_init();
        $handles = $headers = $startedAt = $finishedAt = [];

        foreach ($requests as $i => $request) {
            $handles[$i] = self::handle($request, $headers[$i]);
            curl_multi_add_handle($multi, $handles[$i]);
            $startedAt[$i] = microtime(true);
        }

        do {
            curl_multi_exec($multi, $running);

            while ($done = curl_multi_info_read($multi)) {
                $i = array_search($done['handle'], $handles, true);
                $finishedAt[$i] = microtime(true);

                if ($done['result'] !== CURLE_OK) {
                    throw new RuntimeException('HTTP request failed: '.curl_strerror($done['result']));
                }
            }

            if ($running > 0) {
                if ($whileRunning !== null) {
                    $whileRunning();
                }

                curl_multi_select($multi, 0.01);
            }
        } while ($running > 0);

        return array_map(fn (int $i): ApiResponse => new ApiResponse(
            curl_getinfo($handles[$i], CURLINFO_RESPONSE_CODE),
            $headers[$i] ?? [],
            (string) curl_multi_getcontent($handles[$i]),
            $startedAt[$i],
            $finishedAt[$i],
        ), array_keys($requests));
    }

    /** @param array<string, string>|null $received */
    private static function handle(ApiRequest $request, ?array &$received): CurlHandle
    {
        DisposableDatabaseGuard::approve();

        $headers = ['Accept: application/json', 'Content-Type: application/json', 'Expect:'];

        foreach ($request->headers as $name => $value) {
            $headers[] = "{$name}: {$value}";
        }

        $handle = curl_init(getenv('ORDERFLOW_BASE_URL').$request->path);

        if ($handle === false) {
            throw new RuntimeException('Cannot create a cURL handle.');
        }

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_HEADERFUNCTION => function (CurlHandle $handle, string $line) use (&$received): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $received[strtolower($name)] = trim($value);
                }

                return strlen($line);
            },
        ]);

        $body = $request->rawBody ?? ($request->json === null ? null : json_encode($request->json, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        return $handle;
    }
}
