<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Keeps a valid X-Trace-Id from the caller or creates one, and returns it. */
final class AssignTraceId
{
    private const HEADER = 'X-Trace-Id';

    public function handle(Request $request, Closure $next): Response
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,100}$/D', self::from($request)) !== 1) {
            $request->headers->set(self::HEADER, (string) Str::uuid());
        }

        Log::shareContext(['trace_id' => self::from($request)]);

        $response = $next($request);
        $response->headers->set(self::HEADER, self::from($request));

        return $response;
    }

    public static function from(Request $request): string
    {
        return (string) $request->headers->get(self::HEADER);
    }
}
