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

        // Keep login, assets and Livewire on the OAuth loopback origin during local sign-in.
        $loopback = self::loopback($origin);
        if ($loopback !== null && config('chatgpt_plan.bind_host') === '127.0.0.1' && URL::getRequest()->getSchemeAndHttpHost() === $loopback) {
            $origin = $loopback;
        }
        URL::useOrigin($origin);
        URL::forceScheme($parts['scheme']);
    }

    public static function loopback(?string $url): ?string
    {
        $parts = parse_url(rtrim((string) $url, '/'));
        if (($parts['scheme'] ?? null) !== 'http'
            || ! in_array($parts['host'] ?? null, ['localhost', '127.0.0.1'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ($parts['path'] ?? '') !== '') {
            return null;
        }

        $port = $parts['port'] ?? 80;

        return 'http://127.0.0.1'.($port === 80 ? '' : ':'.$port);
    }
}
