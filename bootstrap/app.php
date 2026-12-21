<?php

use App\Http\Middleware\EnsureOrganizationMember;
use App\Http\Middleware\EnsureWorkspaceAccess;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // POST /broadcasting/auth signs private and presence channel subscriptions
    // for the WebSocket. Session-authenticated, CSRF-checked and rate limited.
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => ['web', 'auth', 'verified', 'throttle:broadcasting']],
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(SecurityHeaders::class);

        // Proxies are read from config/trustedproxy.php on each request.
        // Calling env() here runs before .env is loaded, so it always saw null.
        // Hosts are the APP_URL host plus TRUSTED_HOSTS. Subdomains are not
        // implied, so a forged Host header cannot rewrite password-reset links.
        $middleware->trustHosts(at: function () {
            $hosts = [];

            foreach (config('app.trusted_hosts', []) as $host) {
                if (is_string($host) && $host !== '') {
                    $hosts[] = '^'.preg_quote($host, '/').'$';
                }
            }

            $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

            if (is_string($appHost) && $appHost !== '') {
                $hosts[] = '^'.preg_quote($appHost, '/').'$';
            }

            return array_values(array_unique($hosts));
        }, subdomains: false);

        // Membership is decided before child records (tickets, contacts) are
        // resolved, so a guessed id cannot be distinguished from a missing one.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureWorkspaceAccess::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureOrganizationMember::class);

        $middleware->statefulApi();
        $middleware->authenticateSessions();

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'workspace' => EnsureWorkspaceAccess::class,
            'api.organization' => EnsureOrganizationMember::class,
            'abilities' => CheckAbilities::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // API clients always get JSON errors, even without an Accept header.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Don't expose model class names ("No query results for model [App\Models\Ticket]").
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') && $e->getPrevious() instanceof ModelNotFoundException) {
                return response()->json(['message' => 'Resource not found.'], 404);
            }
        });

        $exceptions->respond(function ($response, Throwable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson() && ! $request->header('X-Inertia')) {
                return $response;
            }

            return match ($response->getStatusCode()) {
                // CSRF token mismatch, usually an expired session. Send the user back with
                // a message instead of Inertia's raw 419 page. The request is still rejected.
                419 => back()->with('error', 'Your session expired. Please refresh the page and try again.'),
                // Rate limited: keep the user on the page and say when to retry.
                429 => back()->with('error', sprintf(
                    'Too many attempts. Please wait %d seconds and try again.',
                    (int) ($response->headers->get('Retry-After') ?: 60),
                )),
                // 413 (request over post_max_size) is left as is: it is raised before the
                // session starts, so a flash message couldn't be stored. The upload form
                // checks the total size before sending, so people normally never see it.
                default => $response,
            };
        });
    })->create();
