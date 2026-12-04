<?php

namespace Tests\Feature\Http;

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Middleware\TrustProxies;
use Tests\TestCase;

class TrustedProxiesTest extends TestCase
{
    /**
     * Register a lightweight probe route that reports how the framework
     * resolved the request scheme and what an absolute URL looks like.
     */
    private function defineSchemeProbeRoute(array $trustedProxies = []): void
    {
        TrustProxies::at($trustedProxies);
        Route::get('/__scheme-probe', fn () => response()->json([
            'secure' => request()->isSecure(),
            'url' => route('filament.admin.auth.logout'),
        ]));
    }

    public function test_forwarded_https_is_trusted_while_urls_follow_the_configured_origin(): void
    {
        $this->defineSchemeProbeRoute(['127.0.0.1']);

        $response = $this->get('/__scheme-probe', ['X-Forwarded-Proto' => 'https']);

        $response->assertSuccessful();

        $this->assertTrue(
            $response->json('secure'),
            'A request forwarded as HTTPS by a trusted proxy must be treated as secure.'
        );
        $this->assertStringStartsWith(
            rtrim(config('app.url'), '/').'/',
            $response->json('url'),
            'Absolute URLs must use the configured canonical origin; production sets an HTTPS APP_URL.'
        );
    }

    public function test_plain_http_request_without_forwarded_proto_stays_insecure(): void
    {
        $this->defineSchemeProbeRoute();

        $response = $this->get('/__scheme-probe');

        $response->assertSuccessful();

        $this->assertFalse(
            $response->json('secure'),
            'A plain HTTP request must not be forced to HTTPS (no blanket forceScheme).'
        );
        $this->assertStringStartsWith('http://', $response->json('url'));
    }

    public function test_untrusted_sender_cannot_spoof_forwarded_https(): void
    {
        $this->defineSchemeProbeRoute(['10.20.0.2']);
        $this->get('/__scheme-probe', ['X-Forwarded-Proto' => 'https'])
            ->assertSuccessful()->assertJsonPath('secure', false);
    }
}
