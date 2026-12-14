<?php

use App\Http\Middleware\EnsureModule;
use App\Http\Middleware\PrivateSession;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Services\Ops\ErrorRecorder;
use App\Services\Ops\PrivateLogManager;
use App\Support\ApiAccessTrail;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(SecurityHeaders::class);
        $middleware->web(
            append: [SetLocale::class, AuthenticateSession::class],
            replace: [StartSession::class => PrivateSession::class],
        );

        // Sanctum ability guards for the token-scoped mobile/CLI API.
        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'module' => EnsureModule::class,
        ]);

        // Behind a TLS-terminating reverse proxy, honour X-Forwarded-* so
        // Laravel sees the real HTTPS scheme (and thus emits Secure cookies /
        // HTTPS URLs). Configure via TRUSTED_PROXIES ('*' to trust all, or a
        // comma-separated list); defaults to trusting none.
        $proxies = array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))));
        if ($proxies !== []) {
            $middleware->trustProxies(
                at: in_array('*', $proxies, true) ? '*' : $proxies,
                headers: Request::HEADER_X_FORWARDED_FOR
                    | Request::HEADER_X_FORWARDED_HOST
                    | Request::HEADER_X_FORWARDED_PORT
                    | Request::HEADER_X_FORWARDED_PROTO,
            );
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // The default reporter logs arbitrary messages, SQL bindings and stack arguments.
        $exceptions->report(function (Throwable $e): void {
            app(ErrorRecorder::class)->record($e);
            Log::error('Server exception', ErrorRecorder::diagnostics($e));
        })->stop();

        // Never flash request bodies to the session. API and JSON requests do
        // not need a redirect or a session error bag, even on web endpoints.
        $exceptions->render(function (ValidationException $e, Request $request): Response {
            if ($request->is('api/*') || $request->isJson() || $request->expectsJson()) {
                return response()->json(['message' => __('Invalid input.'), 'errors' => $e->errors()], $e->status);
            }

            return redirect($e->redirectTo ?? url()->previous())->withErrors($e->errors(), $e->errorBag);
        });

        // A server fault can include request data in its message even outside
        // debug mode (for example an HTTP exception from a storage adapter).
        $exceptions->render(function (Throwable $e, Request $request): ?Response {
            if ($e instanceof AuthenticationException || $e instanceof MissingAbilityException || $e instanceof AuthorizationException || $e instanceof HttpResponseException) {
                return null;
            }
            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            if ($status < 500) {
                return null;
            }

            return $request->is('api/*') || $request->expectsJson() || $request->isJson()
                ? response()->json(['message' => 'Server Error'], $status)
                : response('Server Error', $status);
        });

        // Audit a rejected API request (throttled, with a reason code) so a device
        // that keeps getting 401/403 is diagnosable. Only fires when a bearer was
        // presented; falls through to normal rendering (returns nothing).
        $exceptions->render(function (Throwable $e, Request $request): void {
            if (! $request->is('api/*')) {
                return;
            }
            if ($e instanceof AuthenticationException) {
                ApiAccessTrail::unauthorized($request, 401);
            } elseif ($e instanceof MissingAbilityException || $e instanceof AuthorizationException) {
                ApiAccessTrail::unauthorized($request, 403);
            }
        });
    })->create();

// Only local development can opt into raw diagnostics and the log mailer.
$app->beforeBootstrapping(HandleExceptions::class, static function (Application $app): void {
    if (laravel_cloud() || ! $app->environment('local')) {
        $app->singleton('log', static fn (Application $app) => new PrivateLogManager($app));
    }
});

// Cloud can register a second reporter that serializes exception messages,
// request context and command input. Only send the sanitized events above.
if (laravel_cloud()) {
    $app->beforeBootstrapping(HandleExceptions::class, static function (Application $app): void {
        $app['config']->set('_cloud.exceptions', null);
    });
}

return $app;
