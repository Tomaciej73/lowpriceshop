<?php

namespace Tests\Unit\Services;

use App\Rules\PublicHttpUrl;
use App\Services\Scrapers\PublicHttpClient;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class PublicHttpClientTest extends TestCase
{
    private function client(): PublicHttpClient
    {
        config(['services.scraper.max_redirects' => 3]);

        return new PublicHttpClient(new class extends PublicHttpUrl
        {
            protected function resolveHostIps(string $host): array
            {
                return ['1.1.1.1', '2606:4700:4700::1111'];
            }
        });
    }

    public function test_private_destination_is_rejected_before_any_request(): void
    {
        Http::fake();
        try {
            $this->client()->get(Http::withHeaders([]), 'http://169.254.169.254/latest/meta-data');
            $this->fail('A private destination was accepted.');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public function test_validated_dns_is_pinned_and_environment_proxy_is_disabled(): void
    {
        $options = null;
        Http::fake(function ($request, $settings) use (&$options) {
            $options = $settings;

            return Http::response('product');
        });
        $response = $this->client()->get(Http::withHeaders([]), 'https://shop.test/product');

        $this->assertSame('product', $response->body());
        $this->assertSame(['shop.test:443:1.1.1.1,[2606:4700:4700::1111]'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertSame('', $options['proxy']);
        $this->assertFalse($options['allow_redirects']);
    }

    public function test_redirect_to_private_network_is_rejected_before_contacting_it(): void
    {
        Http::fake(['shop.test/*' => Http::response('', 302, ['Location' => 'https://127.0.0.1/admin'])]);
        try {
            $this->client()->get(Http::withHeaders([]), 'https://shop.test/product');
            $this->fail('A private redirect was accepted.');
        } catch (InvalidArgumentException) {
            Http::assertSentCount(1);
        }
    }

    public function test_relative_public_redirect_is_followed(): void
    {
        Http::fake([
            'https://shop.test/old' => Http::response('', 301, ['Location' => '/new']),
            'https://shop.test/new' => Http::response('new product'),
        ]);
        $response = $this->client()->get(Http::withHeaders([]), 'https://shop.test/old');

        $this->assertSame('new product', $response->body());
        Http::assertSentCount(2);
    }

    public function test_https_downgrade_is_rejected(): void
    {
        Http::fake(['shop.test/*' => Http::response('', 302, ['Location' => 'http://shop.test/product'])]);
        $this->expectException(RuntimeException::class);
        $this->client()->get(Http::withHeaders([]), 'https://shop.test/product');
    }

    public function test_credentials_are_not_forwarded_to_another_origin(): void
    {
        Http::fake([
            'https://shop.test/old' => Http::response('', 302, ['Location' => 'https://other.test/product']),
            'https://other.test/product' => Http::response('product'),
        ]);
        $this->client()->get(Http::withToken('test-token')->withHeaders(['Cookie' => 'session=test']), 'https://shop.test/old');
        Http::assertSent(fn ($request) => $request->url() === 'https://other.test/product'
            && ! $request->hasHeader('Authorization') && ! $request->hasHeader('Cookie'));
    }

    public function test_redirect_loop_is_bounded(): void
    {
        Http::fake(['shop.test/*' => Http::response('', 302, ['Location' => '/loop'])]);
        try {
            $this->client()->get(Http::withHeaders([]), 'https://shop.test/loop');
            $this->fail('An unlimited redirect loop was accepted.');
        } catch (RuntimeException) {
            Http::assertSentCount(4);
        }
    }
}
