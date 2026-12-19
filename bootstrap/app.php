<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Railway/Heroku terminan TLS en un proxy: confiar en el para detectar https
        $middleware->trustProxies(at: '*');
        // ⏱️ Medir cuánto tarda el servidor (encabezado Server-Timing, solo con sesión).
        $middleware->web(append: [\App\Http\Middleware\TiemposServidor::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
