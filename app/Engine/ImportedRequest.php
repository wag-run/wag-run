<?php

namespace App\Engine;

use App\Credentials\HttpAuthenticator;
use App\Models\ApiAction;
use App\Models\Credential;
use App\Models\DelegatedAccess;
use App\Models\Workspace;
use App\Support\Redirects;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Sends one request for an action of an imported API, from the values
 * of its inputs. The action node and its trigger both send through
 * here, so a trigger checks a list with exactly the request the action
 * would send.
 *
 * Redirects are followed by {@see Redirects}, so the credential and the
 * action's header parameters go only to the API's own host, and never
 * over plain HTTP when the API is on HTTPS.
 */
class ImportedRequest
{
    /**
     * @param  Closure(string): mixed  $input  the value of one of the action's inputs, by name
     *
     * @throws RuntimeException when the API has no address, the credential is missing or unusable, a path parameter is empty, a JSON field isn't JSON, or there are too many redirects
     * @throws ConnectionException when the API can't be reached
     * @throws RequestException when the address isn't allowed
     */
    public function send(ApiAction $action, Workspace $workspace, Closure $input, ?Credential $credential): Response
    {
        $import = $action->import;

        if (trim($import->base_url) === '') {
            throw new RuntimeException(__('imports.no_base_url'));
        }

        $authenticate = fn (PendingRequest $request): PendingRequest => $request;

        if ($import->auth) {
            $type = $credential?->credentialType();

            if (! $credential) {
                throw new RuntimeException(__('imports.choose_a_credential'));
            }

            if (! $type instanceof HttpAuthenticator || ! in_array($credential->type, $import->credentialTypes(), true)) {
                throw new RuntimeException(__('imports.credential_unusable'));
            }

            $authenticate = fn (PendingRequest $request): PendingRequest => $type->authenticate($request, $credential->config);
        }

        [$url, $query, $headers, $options] = $this->parts($action, $input);

        if ($credential?->type === DelegatedAccess::CREDENTIAL_TYPE && ! DelegatedAccess::urlMatches(array_values(array_filter((array) ($credential->config['addresses'] ?? []), 'is_string')), $url)) {
            throw new RuntimeException(__('delegated_access.errors.address_not_allowed', ['url' => $url]));
        }

        [$response] = Redirects::follow(function (string $host, bool $trusted, bool $firstHop) use ($workspace, $authenticate, $query, $headers): PendingRequest {
            $request = Http::guarded($workspace)->timeout(30)->acceptJson();

            if ($firstHop && $query !== []) {
                $request->withQueryParameters($query);
            }

            return $trusted ? $authenticate($request->withHeaders($headers)) : $request;
        }, $action->method, $url, $options);

        return $response;
    }

    /**
     * The address the action's request goes to first, with its path filled
     * in, without the query.
     *
     * @param  Closure(string): mixed  $input
     *
     * @throws RuntimeException when a path parameter is empty or a JSON field isn't JSON
     */
    public function url(ApiAction $action, Closure $input): string
    {
        return $this->parts($action, $input)[0];
    }

    /**
     * The address with its path filled in, the query, the headers, and the
     * body with its content type, from the action's inputs. The headers
     * go only to the API's own host; the body goes wherever a redirect that
     * keeps the method sends it.
     *
     * @param  Closure(string): mixed  $input
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, string>, 3: array<string, mixed>}
     *
     * @throws RuntimeException when a path parameter is empty or a JSON field isn't JSON
     */
    protected function parts(ApiAction $action, Closure $input): array
    {
        $path = $action->path;
        $query = [];
        $headers = [];
        $body = [];
        $raw = null;

        foreach ($action->inputs as $definition) {
            $value = $input($definition['name']);

            if ($definition['type'] === 'json' && is_string($value) && trim($value) !== '') {
                $value = json_decode($value, true);

                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw new RuntimeException(__('imports.invalid_json', ['field' => $definition['label']]));
                }
            }

            $empty = $value === null || $value === '' || $value === [];

            match ($definition['in']) {
                'path' => $empty
                    ? throw new RuntimeException(__('imports.missing_path_parameter', ['parameter' => $definition['param']]))
                    : $path = str_replace('{'.$definition['param'].'}', rawurlencode(is_scalar($value) ? (string) $value : (string) json_encode($value)), $path),
                'query' => $empty ? null : $query[$definition['param']] = is_bool($value) ? ($value ? 'true' : 'false') : $value,
                'header' => $empty ? null : $headers[$definition['param']] = is_scalar($value) ? (string) $value : (string) json_encode($value),
                'body' => $definition['param'] === '' ? $raw = $value : ($empty && ! $definition['required'] ? null : $body[$definition['param']] = $value),
                default => null,
            };
        }

        $options = [];
        $contentType = $action->body['content_type'] ?? null;

        if ($action->body !== null) {
            if ($action->body['mode'] === 'fields') {
                $options['json'] = $body;
            } elseif ($raw !== null && $raw !== '') {
                $options = is_string($raw) ? ['body' => $raw] : ['json' => $raw];
                $options['headers'] = ['Content-Type' => (string) $contentType];
            }
        }

        return [rtrim($action->import->base_url, '/').'/'.ltrim($path, '/'), $query, $headers, $options];
    }
}
