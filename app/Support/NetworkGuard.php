<?php

namespace App\Support;

use Closure;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * Decides whether a workflow may call a URL. Private, loopback, link-local
 * and other internal addresses are blocked unless the host or address is on
 * the workspace's internal-address allowlist.
 *
 * Laravel HTTP requests use it through the `guarded()` macro, as in
 * `Http::guarded($allowlist)->get($url)`, which adds {@see middleware()}.
 */
class NetworkGuard
{
    /**
     * Ranges that are internal in addition to what PHP's private and
     * reserved range filters already cover.
     */
    public const EXTRA_INTERNAL_RANGES = [
        '0.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24', '198.18.0.0/15', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', 'fc00::/7', 'fe80::/10', 'ff00::/8',
    ];

    /**
     * The ranges PHP's private and reserved range filters cover, for a
     * check that runs outside PHP, such as the Browse node's proxy.
     */
    public const FILTERED_RANGES = [
        '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7', '::ffff:0:0/96',
    ];

    /**
     * Cloud metadata services, which no allowlist may open: they hand out the
     * server's own cloud credentials.
     */
    public const METADATA_RANGES = ['169.254.169.254/32', '169.254.170.2/32', '169.254.170.23/32', '100.100.100.200/32', 'fd00:ec2::254/128'];

    /**
     * The allowlist of the code running inside {@see guarding()}, if any.
     */
    protected static ?AddressAllowlist $scoped = null;

    public function __construct(protected HostResolver $resolver) {}

    /**
     * Run code that makes HTTP requests through a client it builds itself,
     * such as an SDK's, with every one of them checked and pinned.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function guarding(AddressAllowlist $allowlist, callable $callback): mixed
    {
        $previous = static::$scoped;
        static::$scoped = $allowlist;

        try {
            return $callback();
        } finally {
            static::$scoped = $previous;
        }
    }

    /**
     * Guzzle middleware for every HTTP client request, which guards only
     * requests sent inside {@see guarding()}.
     *
     * @return Closure(callable): Closure
     */
    public static function scopedMiddleware(): Closure
    {
        return fn (callable $handler) => fn (RequestInterface $request, array $options) => static::$scoped === null
            ? $handler($request, $options)
            : (app(static::class)->middleware(static::$scoped))($handler)($request, $options);
    }

    /**
     * Every range {@see isInternal()} treats as internal. A check that uses
     * them must first turn an IPv6 address that carries an IPv4 one, such as
     * ::ffff:10.0.0.1 or 64:ff9b::a00:1, into that IPv4 address, as
     * isInternal() does.
     *
     * @return list<string>
     */
    public static function internalRanges(): array
    {
        return [...self::FILTERED_RANGES, ...self::EXTRA_INTERNAL_RANGES];
    }

    /**
     * Check a URL and return where to connect: the host, port, and the
     * vetted address to pin the connection to.
     *
     * @return array{host: string, port: int, ip: string}
     *
     * @throws RuntimeException when the URL is not allowed
     */
    public function check(string $url, AddressAllowlist $allowlist): array
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new RuntimeException(__('network.only_http_and_https_urls'));
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $addresses = $this->resolver->resolve($host);

        if ($addresses === []) {
            throw new RuntimeException(__('network.could_not_resolve_host', ['host' => $host]));
        }

        foreach ($addresses as $ip) {
            if (static::isMetadata($ip)) {
                throw new RuntimeException(__('network.host_resolves_to_the_internal', ['host' => $host, 'ip' => $ip]));
            }

            if (static::isInternal($ip) && ! $allowlist->allows($host, $ip)) {
                throw new RuntimeException(__('network.host_resolves_to_the_internal', ['host' => $host, 'ip' => $ip]));
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $addresses[0]];
    }

    /**
     * Guzzle middleware that checks every request it sends, redirect hops
     * included, and pins the connection to the address that was checked, so
     * DNS can't answer differently by the time curl connects.
     *
     * @return Closure(callable): Closure
     */
    public function middleware(AddressAllowlist $allowlist): Closure
    {
        return fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler, $allowlist) {
            $target = $this->check((string) $request->getUri(), $allowlist);
            $ip = str_contains($target['ip'], ':') ? "[{$target['ip']}]" : $target['ip'];
            $options['curl'][CURLOPT_RESOLVE] = ["{$target['host']}:{$target['port']}:{$ip}"];

            return $handler($request, $options);
        };
    }

    public static function isMetadata(string $ip): bool
    {
        $ip = static::embeddedIpv4($ip) ?? $ip;

        return array_any(self::METADATA_RANGES, fn (string $range) => AddressAllowlist::ipMatches($ip, $range));
    }

    public static function isInternal(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return true;
        }

        $ipv4 = static::embeddedIpv4($ip);

        if ($ipv4 !== null) {
            return static::isInternal($ipv4);
        }

        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return true;
        }

        foreach (self::EXTRA_INTERNAL_RANGES as $range) {
            if (AddressAllowlist::ipMatches($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The IPv4 address an IPv6 address stands for: an IPv4-mapped address in
     * ::ffff:0:0/96, or a NAT64 one in 64:ff9b::/96, which a DNS64 resolver
     * on an IPv6-only network returns for a host that only has IPv4. Null
     * for any other address.
     */
    public static function embeddedIpv4(string $ip): ?string
    {
        $bytes = @inet_pton($ip);

        if ($bytes === false || strlen($bytes) !== 16) {
            return null;
        }

        $prefix = substr($bytes, 0, 12);

        if ($prefix !== str_repeat("\0", 10)."\xff\xff" && $prefix !== "\x00\x64\xff\x9b".str_repeat("\0", 8)) {
            return null;
        }

        return inet_ntop(substr($bytes, 12)) ?: null;
    }
}
