<?php

namespace App\Services\Scrapers;

use App\Exceptions\InsecureRedirectException;
use App\Rules\PublicHttpUrl;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/** Validate every destination and pin its DNS answer for the actual connection. */
class PublicHttpClient
{
    public ?string $lastUrl = null;
    public function __construct(private PublicHttpUrl $rule) {}

    public function get(PendingRequest $request, string $url): Response
    {
        $limit = (int) config('services.scraper.max_redirects');
        for ($redirect = 0; $redirect <= $limit; $redirect++) {
            $ips = $this->rule->resolvePublicAddresses($url);
            $uri = new Uri($url);
            $host = trim($uri->getHost(), '[]');
            $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
            $resolve = [];
            if (! filter_var($host, FILTER_VALIDATE_IP)) {
                $addresses = implode(',', array_map(fn (string $ip) => str_contains($ip, ':') ? '['.$ip.']' : $ip, $ips));
                $resolve[] = $host.':'.$port.':'.$addresses;
            }
            // A proxy would resolve the target independently and bypass DNS pinning.
            $response = (clone $request)->withoutRedirecting()->withOptions([
                'proxy' => '',
                'curl' => [CURLOPT_RESOLVE => $resolve, CURLOPT_FRESH_CONNECT => true],
            ])->get($url);
            if (! in_array($response->status(), [301, 302, 303, 307, 308], true) || ! $response->header('Location')) {
                $this->lastUrl = $url;
                return $response;
            }
            $next = UriResolver::resolve($uri, new Uri($response->header('Location')));
            if ($uri->getScheme() === 'https' && $next->getScheme() !== 'https') {
                throw new InsecureRedirectException(__('An HTTPS address cannot redirect to HTTP.'));
            }
            if ($uri->getScheme() !== $next->getScheme() || $uri->getHost() !== $next->getHost() || $uri->getPort() !== $next->getPort()) {
                $request = (clone $request)->withOptions(['auth' => null, 'cookies' => false])
                    ->withRequestMiddleware(function (RequestInterface $redirected): RequestInterface {
                        foreach (['Authorization', 'Proxy-Authorization', 'Cookie', 'Host'] as $name) {
                            $redirected = $redirected->withoutHeader($name);
                        }

                        return $redirected;
                    });
            }
            $url = (string) $next;
        }

        throw new RuntimeException(__('Too many redirects.'));
    }
}
