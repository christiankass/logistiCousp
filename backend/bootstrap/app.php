<?php

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Http\Controllers\HealthController;
use App\Modules\Core\Http\Middleware\AssignRequestId;
use App\Modules\Core\Http\Middleware\EnsureIdempotency;
use App\Modules\Core\Http\Middleware\EnsurePasswordChanged;
use App\Modules\Core\Http\Middleware\SetDatabaseContext;
use App\Modules\Core\Http\Middleware\SetLocale;
use App\Modules\Core\Support\ProblemDetails;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        then: function () {
            Route::get('/health', HealthController::class)->name('health');
        },
    )
    ->withCommands([__DIR__.'/../app/Modules/Core/Console'])
    ->withMiddleware(function (Middleware $middleware): void {
        // Globaux : les erreurs hors route (404) sont aussi traduites.
        $middleware->prepend([AssignRequestId::class, SetLocale::class]);
        // Mot de passe à changer : seules /me, /auth/password et /auth/logout restent ouvertes.
        $middleware->api(append: [SetDatabaseContext::class, EnsurePasswordChanged::class]);
        $middleware->alias([
            'idempotent' => EnsureIdempotency::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return ProblemDetails::render($e, $request);
            }

            return null;
        });
        $exceptions->dontReport([ApiProblem::class]);
    })->create();
