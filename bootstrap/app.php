<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustHosts(at: fn () => ['^'.preg_quote(parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost', '/').'$'], subdomains: false);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['current', 'password', 'code', 'secret']);
        $exceptions->dontReport([UniqueConstraintViolationException::class]);
        $exceptions->report(function (Throwable $error): bool {
            for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
                if (! $cause instanceof PDOException) {
                    continue;
                }

                // Driver messages and exception traces can contain row values even with bindings masked.
                $state = (string) ($cause->errorInfo[0] ?? $cause->getCode());
                $driverCode = (string) ($cause->errorInfo[1] ?? '');
                $operation = null;
                if ($cause instanceof QueryException && preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|ALTER|CREATE|DROP|REPLACE|WITH)\b/i', $cause->getSql(), $matches)) {
                    $operation = strtoupper($matches[1]);
                }
                Log::error('Database operation failed.', [
                    'action' => Route::currentRouteAction() ?? Route::current()?->uri(),
                    'sql_operation' => $operation,
                    'error_type' => class_basename($cause),
                    'sqlstate' => preg_match('/^[A-Z0-9]{5}$/D', $state) ? $state : null,
                    'driver_code' => ctype_digit($driverCode) ? (int) $driverCode : null,
                ]);

                return false;
            }

            return true;
        });
        $exceptions->render(function (UniqueConstraintViolationException $error, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => '同時に登録されたデータがあります。内容を確認して再度お試しください。'], 409);
            }
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
