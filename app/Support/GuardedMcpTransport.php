<?php

namespace App\Support;

use Closure;
use Illuminate\Http\Client\PendingRequest;
use Laravel\Mcp\Client\Transport\HttpTransport;
use Psr\Http\Message\RequestInterface;

/**
 * laravel/mcp's streamable HTTP transport with every request it sends
 * prepared by the caller: guarded against internal addresses and given the
 * authentication of a workspace setting. Like the original, it never follows
 * redirects, so the authentication only goes to the server's own URL.
 *
 * The original asks Guzzle to stream responses, which sends requests
 * through PHP's stream handler. That handler can't pin a connection to the
 * address the network guard checked, so responses are read whole through
 * curl instead. A POST's answer, even as server-sent events, ends with the
 * response to that request, so nothing waits on a stream that stays open.
 */
class GuardedMcpTransport extends HttpTransport
{
    /**
     * @param  Closure(PendingRequest): PendingRequest  $prepare
     */
    public function __construct(string $url, protected Closure $prepare)
    {
        parent::__construct($url);
    }

    /**
     * @param  array<string, string>  $headers
     */
    protected function request(array $headers = []): PendingRequest
    {
        return ($this->prepare)(parent::request($headers))
            ->withMiddleware(fn (callable $handler) => fn (RequestInterface $request, array $options) => $handler($request, ['stream' => false] + $options));
    }
}
