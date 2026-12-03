<?php

use App\Http\Middleware\KeepSsoRedirectOnSite;
use App\Http\Middleware\ApplyUiLocale;
use App\Http\Middleware\RequireActiveAccount;
use App\Http\Middleware\AuditRequest;
use App\Services\Helpers\ScheduleHelper;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

$trustedProxies = env('TRUSTED_PROXIES', '');

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule) {
        // Register all scheduled jobs.
        ScheduleHelper::registerSchedule($schedule);
    })
    ->withMiddleware(function (Middleware $middleware) use ($trustedProxies) {
        $middleware->append(AuditRequest::class);
        // Trust the reverse proxy so forwarded headers (notably
        // X-Forwarded-Proto) are honoured. Without this, requests behind an
        // SSL-terminating proxy are seen as plain HTTP and absolute URLs such
        // as the Filament logout form action are generated over http://.
        $middleware->trustProxies(
            at: $trustedProxies === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', (string) $trustedProxies)))),
        );

        // Laravel sends guests to a route named "login", which this app does not have.
        // AuthenticateSession logs the user out after a password change, and the next
        // request then failed with "Route [login] not defined" (#236).
        $middleware->redirectGuestsTo(fn () => route('filament.admin.auth.login'));

        // The SSO plugin redirects to the Referer after a login. Keep that on this site.
        $middleware->appendToGroup('web', KeepSsoRedirectOnSite::class);
        $middleware->appendToGroup('web', ApplyUiLocale::class);
        $middleware->appendToGroup('api', RequireActiveAccount::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->context(fn () => ['request_id' => request()->attributes->get('diagnostic_request_id')]);
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response) {
            if ($id = request()->attributes->get('diagnostic_request_id')) {
                $response->headers->set('X-Request-ID', $id);
            }
            return $response;
        });
    })->create();
