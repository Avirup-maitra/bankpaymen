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
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, \App\Http\Middleware\EnsureMenuAccess::class);
        $middleware->prependToPriorityList(\App\Http\Middleware\EnsureMenuAccess::class, \App\Http\Middleware\EnsurePasswordChanged::class);
        $middleware->prependToPriorityList(\App\Http\Middleware\EnsurePasswordChanged::class, \App\Http\Middleware\EnsureMfaVerified::class);
        $middleware->prependToPriorityList(\App\Http\Middleware\EnsureMfaVerified::class, \App\Http\Middleware\EnsureActiveAccount::class);
        $middleware->web(append: [
            \App\Http\Middleware\EnsureActiveAccount::class,
            \App\Http\Middleware\EnsureMfaVerified::class,
            \App\Http\Middleware\EnsurePasswordChanged::class,
            \App\Http\Middleware\PrivateResponseHeaders::class,
            \App\Http\Middleware\EnsureMenuAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
