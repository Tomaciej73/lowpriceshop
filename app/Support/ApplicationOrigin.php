<?php

namespace App\Support;

use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

/** Use the configured public origin even when a proxy connects over HTTP. */
final class ApplicationOrigin
{
    public static function apply(): void
    {
        $origin = trim((string) config('app.url'));
        if (! str_contains($origin, '://')) {
            $origin = (app()->environment('local', 'testing') ? 'http://' : 'https://').$origin;
        }
        $parts = parse_url($origin);
        if (! is_array($parts) || empty($parts['host'])
            || ! in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('APP_URL musi zawierać adres HTTP(S) aplikacji bez danych logowania, parametrów zapytania i fragmentu.');
        }
        $origin = rtrim($origin, '/');
        config(['app.url' => $origin]);
        if ($parts['scheme'] === 'https') {
            // A TLS-terminating proxy can make the backend request look insecure.
            config(['session.secure' => true]);
        }
        URL::useOrigin($origin);
        URL::forceScheme($parts['scheme']);
    }
}
