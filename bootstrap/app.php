<?php

use App\Http\Middleware\CheckRoleOrPermission;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureClientIsolation;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return tap(Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->web(append: [
            EnsureActiveUser::class,
        ]);

        $middleware->alias([
            'role_or_permission' => CheckRoleOrPermission::class,
            'client.isolation' => EnsureClientIsolation::class,
            'active.user' => EnsureActiveUser::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash('aisensy_api_key');
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (RuntimeException $e, Request $request) {
            if ($e::class !== RuntimeException::class || $request->is('api/*') || $request->expectsJson()) {
                return null;
            }

            return back()
                ->withInput($request->except(['password', 'password_confirmation', 'current_password', 'new_password', 'new_password_confirmation', 'aisensy_api_key']))
                ->withErrors(['operation' => $e->getMessage()]);
        });
    })->create(), function (Application $app): void {
        $customStorage = $_SERVER['APP_STORAGE_PATH'] ?? $_ENV['APP_STORAGE_PATH'] ?? null;
        if (is_string($customStorage) && $customStorage !== '') {
            $app->useStoragePath($customStorage);
        }
    });
