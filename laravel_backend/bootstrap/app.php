<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: env('TRUSTED_PROXIES', '*'));
        $middleware->alias([
            'role' => App\Http\Middleware\EnsureRole::class,
            'not_suspended' => App\Http\Middleware\EnsureNotSuspended::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(function (ValidationException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $firstError = collect($exception->errors())->flatten()->first() ?? 'Validasi formulir gagal.';

            return response()->json([
                'status' => 'error',
                'message' => $firstError,
                'errors' => $exception->errors(),
            ], 422);
        });
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json(['status' => 'error', 'message' => 'Autentikasi diperlukan.'], 401);
        });
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'status' => 'error',
                'message' => $exception->getMessage() ?: match ($exception->getStatusCode()) {
                    403 => 'Anda tidak memiliki kewenangan untuk mengakses tindakan ini.',
                    404 => 'Data yang diminta tidak ditemukan.',
                    409 => 'Permintaan bertentangan dengan status data saat ini.',
                    default => 'Permintaan tidak dapat diproses.',
                },
            ], $exception->getStatusCode());
        });
    })->create();
