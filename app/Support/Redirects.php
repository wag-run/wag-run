<?php

namespace App\Support;

use Closure;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Follows redirects one hop at a time, rather than leaving them to Guzzle,
 * so the caller decides what each hop gets. Guzzle drops only the
 * Authorization and Cookie headers when a redirect changes host, so a key
 * in any other header would go along to wherever the redirect points.
 *
 * A hop is trusted when it is on the first URL's host and, if that URL is
 * HTTPS, still over HTTPS. Only a trusted hop should get the authentication
 * and the caller's own headers. Only the first hop is the URL itself: a
 * redirect's Location is the whole address to go to, so query parameters
 * belong on the first hop alone.
 */
class Redirects
{
    public const MAX = 5;

    /**
     * Send the request, following up to {@see MAX} redirects.
     *
     * @param  Closure(string $host, bool $trusted, bool $firstHop, string $url): PendingRequest  $request  builds the request for one hop, given the URL it goes to
     * @param  array<string, mixed>  $options  the body and its headers, dropped when a redirect turns the request into a GET
     * @return array{0: Response, 1: string} the last response and the URL it came from
     *
     * @throws ConnectionException
     * @throws RuntimeException after too many redirects
     */
    public static function follow(Closure $request, string $method, string $url, array $options = []): array
    {
        $originHost = strtolower((string) parse_url($url, PHP_URL_HOST));
        $originIsSecure = strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';

        for ($hop = 0; ; $hop++) {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $trusted = $host === $originHost && (! $originIsSecure || strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https');
            $response = $request($host, $trusted, $hop === 0, $url)->withoutRedirecting()->send($method, $url, $options);

            if (! $response->redirect() || ! $response->header('Location')) {
                return [$response, $url];
            }

            if ($hop >= self::MAX) {
                throw new RuntimeException(__('network.too_many_redirects'));
            }

            $url = (string) UriResolver::resolve(new Uri($url), new Uri($response->header('Location')));

            if ($response->status() === 303 || (in_array($response->status(), [301, 302], true) && $method !== 'GET' && $method !== 'HEAD')) {
                $method = 'GET';
                $options = [];
            }
        }
    }
}
