<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        // Token pengunjung (cookie HttpOnly) untuk semua endpoint /api.
        // Dipasang sebagai middleware global agar berjalan sebelum route model binding.
        // statefulApi() dan HandleCors buatan sendiri dilepas: frontend dan backend
        // satu origin lewat proxy, sehingga tidak butuh CORS khusus maupun session Sanctum.
        $middleware->append(\App\Http\Middleware\EnsureVisitorSession::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
