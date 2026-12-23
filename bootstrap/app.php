<?php

use App\Http\Middleware\EnsureSignInAllowedHere;
use App\Http\Middleware\EnsureTwoFactorWhereRequired;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveCurrentOrganization;
use App\Services\McpServerSignIn;
use App\Support\ErrorPage;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // A password change or reset signs out every other browser: each
        // session, and each remember-me cookie, carries the password it began with.
        $middleware->web(append: [
            AuthenticateSession::class,
            ResolveCurrentOrganization::class,
            EnsureUserIsActive::class,
            EnsureSignInAllowedHere::class,
            EnsureTwoFactorWhereRequired::class,
            HandleInertiaRequests::class,
        ]);

        // Secret, credential and data store values are kept exactly as typed, spaces included, as the Livewire pages kept them.
        $middleware->trimStrings(except: [
            fn (Request $request): bool => $request->is('w/*/secrets', 'w/*/secrets/*', 'w/*/credentials', 'w/*/credentials/*', 'w/*/data-store', 'w/*/data-store/*', 'w/*/workflows/*/nodes/*', 'w/*/workflows/*/variables', 'w/*/workflows/*/variables/*', 'w/*/workflows/*/preview', 'w/*/workflows/*/preview-starting-value', 'w/*/workflows/*/run', 'w/*/workflows/*/test'),
        ]);

        $middleware->api(append: [
            ResolveCurrentOrganization::class,
            EnsureUserIsActive::class,
        ]);

        // A client signing in to a workflow's MCP server that only members of one
        // sign-in provider may call goes straight to that provider.
        $middleware->redirectGuestsTo(function (Request $request): string {
            $provider = app(McpServerSignIn::class)->providerFor($request);

            return $provider ? route('oidc.redirect', $provider) : route('login');
        });

        $middleware->validateCsrfTokens(except: ['hooks/*', 'integrations/events/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->respond(ErrorPage::forInertia(...));
    })->create();
