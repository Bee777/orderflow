<?php

namespace App\Providers;

use App\Models\User;
use App\Support\QueryDiagnostics;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(QueryDiagnostics::class);
    }

    public function boot(): void
    {
        // Blocks migrate:fresh, refresh, reset, rollback and db:wipe everywhere.
        DB::prohibitDestructiveCommands();

        Model::shouldBeStrict();

        // Uses the default connection, the primary, so revocation is immediate.
        Auth::viaRequest('api-token', fn (Request $request): ?User => $request->bearerToken() === null
            ? null
            : User::where('api_token_hash', User::hashToken($request->bearerToken()))->first());

        if (config('orderflow.db_diagnostics') && ! $this->app->runningInConsole()) {
            $this->enableQueryDiagnostics();
        }
    }

    private function enableQueryDiagnostics(): void
    {
        $diagnostics = $this->app->make(QueryDiagnostics::class);

        Event::listen(QueryExecuted::class, $diagnostics->queryExecuted(...));
        Event::listen(TransactionBeginning::class, $diagnostics->transactionStarted(...));
        Event::listen(TransactionRolledBack::class, $diagnostics->transactionRolledBack(...));

        $this->app->make(Kernel::class)->pushMiddleware(QueryDiagnostics::class);
    }
}
