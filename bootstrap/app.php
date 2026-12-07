<?php

use App\Http\Middleware\EnsureCompanyHoldsPlatform;
use App\Http\Middleware\EnsureCurrentTeam;
use App\Http\Middleware\EnsurePlatformOperator;
use App\Http\Middleware\FollowBusinessContext;
use App\Http\Middleware\RefuseLocalSignIn;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Jetstream\Http\Middleware\AuthenticateSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Global, so error pages, /up and the CSP report endpoint carry the headers too (R-25).
        $middleware->append(SecurityHeaders::class);

        $middleware->web(append: [
            AuthenticateSession::class,
            // R-81: companies, roles and access follow InfoDot during the session (off unless DOTCONNECT_ENABLED).
            FollowBusinessContext::class,
            EnsureCurrentTeam::class,
            // R-50: after the current team is settled, ask whether that company still holds Dot.Files.
            EnsureCompanyHoldsPlatform::class,
        ]);

        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR |
            Request::HEADER_X_FORWARDED_HOST |
            Request::HEADER_X_FORWARDED_PORT |
            Request::HEADER_X_FORWARDED_PROTO
        );

        $middleware->alias([
            'verified' => EnsureEmailIsVerified::class,
            'operator' => EnsurePlatformOperator::class,
            'local.signin' => RefuseLocalSignIn::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
