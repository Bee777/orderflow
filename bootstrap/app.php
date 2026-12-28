<?php

use App\Exceptions\ApiException;
use App\Http\Middleware\AssignTraceId;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        then: function (): void {
            // Process liveness only. Deliberately does not touch a database.
            Route::get('/up', fn () => response()->json(['status' => 'ok']));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignTraceId::class);
        // There is no login page. Always answer 401.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn () => true);

        // Give framework errors the same shape as our own.
        $exceptions->render(fn (AuthenticationException $e) => ApiException::unauthenticated()->render());
        $exceptions->render(fn (ValidationException $e) => ApiException::validationFailed($e->errors())->render());
        $exceptions->render(fn (HttpExceptionInterface $e) => ApiException::http($e)->render());
        $exceptions->render(fn (Throwable $e) => config('app.debug') ? null : ApiException::internal()->render());
    })->create();
