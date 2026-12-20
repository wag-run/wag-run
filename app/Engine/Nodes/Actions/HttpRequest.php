<?php

namespace App\Engine\Nodes\Actions;

use App\Credentials\HttpAuthenticator;
use App\Credentials\OAuthCredentialType;
use App\Credentials\Types\McpOAuth;
use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\RetryPolicy;
use App\Enums\NodeKind;
use App\Models\DelegatedAccess;
use App\Services\OAuthConnections;
use App\Services\WorkflowFiles;
use App\Support\Redirects;
use App\Support\RunChain;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Makes an HTTP request, optionally authenticated with a workspace setting.
 * Internal addresses are refused unless allowlisted, on every redirect hop,
 * and the connection is pinned to the address that was checked.
 *
 * Redirects are followed by {@see Redirects}, one hop at a time, so this
 * node decides what a hop gets: the authentication and the node's headers
 * go only to the host the URL names, and never over plain HTTP after HTTPS.
 * The query parameters are added to the first request only, since a
 * redirect's Location is the whole address to go to.
 */
class HttpRequest extends Node
{
    public const MAX_BODY_BYTES = 1_048_576;

    public static function type(): string
    {
        return 'core.http_request';
    }

    public function label(): string
    {
        return __('nodes.http_request.http_call');
    }

    public function description(): string
    {
        return __('nodes.http_request.makes_an_http_request_optionally');
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return __('nodes.http_request.integrations');
    }

    public function icon(): string
    {
        return 'globe-alt';
    }

    public function timeout(): int
    {
        return 360;
    }

    public function inputs(): array
    {
        return [
            new Field('method', __('common.method'), Field::SELECT, required: true, default: 'GET', options: array_combine(
                ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'],
                ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'],
            )),
            new Field('url', __('nodes.http_request.url'), Field::TEXT, required: true, templated: true),
            new Field('credential', __('common.authentication'), Field::CREDENTIAL, credentialTypes: ['http_basic', 'api_token', DelegatedAccess::CREDENTIAL_TYPE]),
            new Field('query', __('common.query_parameters'), Field::KEY_VALUE, templated: true),
            new Field('headers', __('common.headers'), Field::KEY_VALUE, templated: true),
            new Field('body_type', __('common.body'), Field::SELECT, default: 'none', options: [
                'none' => __('nodes.http_request.none'), 'json' => __('nodes.http_request.json'), 'form' => __('common.form_fields'), 'raw' => __('nodes.http_request.raw_text'), 'file' => __('nodes.http_request.a_file'),
            ]),
            new Field('file', __('nodes.http_request.file'), Field::TEXT, templated: true, description: __('nodes.http_request.file_help'), visibleWhen: ['body_type' => 'file']),
            new Field('body', __('nodes.http_request.json_or_raw_body'), Field::TEXTAREA, templated: true, visibleWhen: ['body_type' => ['json', 'raw']], jsonWhen: ['body_type' => 'json']),
            new Field('form', __('common.form_fields'), Field::KEY_VALUE, templated: true, description: __('nodes.http_request.form_files_help'), visibleWhen: ['body_type' => 'form']),
            new Field('timeout', __('common.timeout_seconds'), Field::NUMBER, default: 30),
            new Field('follow_redirects', __('nodes.http_request.follow_redirects'), Field::BOOLEAN, default: true),
            new Field('fail_on_error', __('nodes.http_request.fail_on_an_error_status'), Field::BOOLEAN, default: true),
            new Field('save_as_file', __('nodes.http_request.save_response_as_file'), Field::BOOLEAN, default: false, description: __('nodes.http_request.save_response_as_file_help')),
            new Field('allow_insecure', __('nodes.http_request.allow_insecure'), Field::BOOLEAN, default: false, description: __('nodes.http_request.allow_insecure_help')),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('status', __('nodes.http_request.status_code'), 'number'),
            new Output('ok', __('nodes.http_request.succeeded_2xx'), 'boolean'),
            new Output('headers', __('common.headers'), 'object'),
            new Output('body', __('common.body'), 'any', __('nodes.http_request.decoded_json_when_the_response')),
            new Output('file', __('nodes.http_request.response_file'), 'file', __('nodes.http_request.response_file_help')),
        ];
    }

    public function execute(NodeContext $context): NodeResult
    {
        $method = strtoupper((string) $context->input('method', 'GET'));
        $url = trim((string) $context->input('url'));
        $options = $this->bodyOptions($context);

        if ($options instanceof NodeResult) {
            return $options;
        }

        $download = null;

        if ($context->input('save_as_file')) {
            $download = tempnam(sys_get_temp_dir(), 'wag-download-');

            if ($download === false) {
                return NodeResult::fail(__('run_files.no_temporary_file'));
            }

            $options['sink'] = $download;
            $limit = (int) config('workflows.files.max_bytes');
            $options['progress'] = function (int $expected, int $received) use ($limit) {
                if ($expected > $limit || $received > $limit) {
                    throw new RuntimeException(__('run_files.too_large', ['limit' => round($limit / 1048576).' MB']));
                }
            };
        }

        try {
            return $this->send($context, $method, $url, $options, $download);
        } finally {
            if ($download !== null && is_file($download)) {
                @unlink($download);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function send(NodeContext $context, string $method, string $url, array $options, ?string $download): NodeResult
    {
        $entryId = DelegatedAccess::idFromReference($context->input('credential'));

        if ($entryId !== null && ! (DelegatedAccess::query()->find($entryId)?->allowsUrl($url) ?? true)) {
            return NodeResult::fail(__('delegated_access.errors.address_not_allowed', ['url' => $url]), retryable: false);
        }

        try {
            [$response, $url] = $context->input('follow_redirects', true)
                ? Redirects::follow(fn (string $host, bool $trusted, bool $firstHop, string $hopUrl) => $this->request($context, $host, $trusted, $firstHop, $hopUrl), $method, $url, $options)
                : [$this->request($context, strtolower((string) parse_url($url, PHP_URL_HOST)), url: $url)->send($method, $url, $options), $url];
        } catch (ConnectionException $e) {
            return NodeResult::fail(__('nodes.http_request.connection_failed_message', ['message' => $e->getMessage()]));
        } catch (RequestException $e) {
            return NodeResult::fail($e->getPrevious()?->getMessage() ?? $e->getMessage(), retryable: false);
        } catch (RuntimeException $e) {
            return NodeResult::fail($e->getMessage(), retryable: false);
        }

        try {
            $output = $this->responseOutput($context, $response, $url, $download);
        } catch (RuntimeException $e) {
            return NodeResult::fail($e->getMessage(), retryable: false);
        }

        if ($context->input('fail_on_error', true) && $response->status() >= 400) {
            return NodeResult::fail(
                __('nodes.http_request.http_status_reason', ['status' => $response->status(), 'reason' => $response->reason()]),
                retryable: RetryPolicy::isRetryableStatus($response->status()),
                output: $output,
            );
        }

        return NodeResult::complete($output);
    }

    /**
     * @param  bool  $trusted  whether this hop may get the authentication and the node's headers
     * @param  bool  $firstHop  whether this is the request to the URL itself, not a redirect
     */
    protected function request(NodeContext $context, string $host, bool $trusted = true, bool $firstHop = true, ?string $url = null): PendingRequest
    {
        $request = Http::guarded($context->workspace())
            ->timeout(max(1, min(300, (int) $context->input('timeout', 30))))
            ->withOptions([
                'allow_redirects' => false,
                'verify' => ! $context->input('allow_insecure', false),
            ])
            ->withHeaders($trusted ? array_filter((array) $context->input('headers', []), fn ($value, $key) => $key !== '', ARRAY_FILTER_USE_BOTH) : []);

        if (RunChain::isOwnHost($host)) {
            $request->withHeaders([RunChain::HEADER => RunChain::headerFor($context->execution)]);
        }

        $query = $firstHop ? array_filter((array) $context->input('query', []), fn ($value, $key) => $key !== '', ARRAY_FILTER_USE_BOTH) : [];

        if ($query !== []) {
            $request->withQueryParameters($query);
        }

        $credential = $trusted ? $context->credential($context->input('credential')) : null;

        if ($credential) {
            $type = $credential->credentialType();

            if (! $type instanceof HttpAuthenticator) {
                throw new RuntimeException(__('nodes.http_request.credential_cannot_be_used_for_http', ['name' => $credential->description]));
            }

            // Every hop, redirects included, must be under one of the entry's
            // addresses: scheme, host, port, and path.
            if ($credential->type === DelegatedAccess::CREDENTIAL_TYPE && ! DelegatedAccess::urlMatches(array_values(array_filter((array) ($credential->config['addresses'] ?? []), 'is_string')), $url ?? "https://{$host}")) {
                throw new RuntimeException(__('delegated_access.errors.address_not_allowed', ['url' => $url ?? $host]));
            }

            // An MCP server's sign-in is for that server only, as McpServers enforces.
            if ($type instanceof McpOAuth && strtolower((string) parse_url(McpOAuth::serverUrl($credential->config), PHP_URL_HOST)) !== $host) {
                throw new RuntimeException(__('credentials.mcp_oauth.wrong_server', ['name' => $credential->description, 'expected' => parse_url(McpOAuth::serverUrl($credential->config), PHP_URL_HOST), 'host' => $host]));
            }

            $config = $type instanceof OAuthCredentialType
                ? [...$credential->config, 'access_token' => app(OAuthConnections::class)->accessToken($credential)]
                : $credential->config;

            $request = $type->authenticate($request, $config);
        }

        return $request;
    }

    /**
     * @return array<string, mixed>|NodeResult
     */
    protected function bodyOptions(NodeContext $context): array|NodeResult
    {
        $body = $context->input('body');

        if ($context->input('body_type') === 'json' && is_string($body)) {
            $body = json_decode($body, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                return NodeResult::fail(__('nodes.http_request.json_body_is_not_valid', ['error' => json_last_error_msg()]), retryable: false);
            }
        }

        if ($context->input('body_type') === 'file') {
            return $this->fileBody($context);
        }

        if ($context->input('body_type') === 'form') {
            return $this->formBody($context);
        }

        return match ($context->input('body_type', 'none')) {
            'json' => ['json' => $body],
            'raw' => ['body' => is_scalar($body) ? (string) $body : json_encode($body)],
            default => [],
        };
    }

    /**
     * A text body over MAX_BODY_BYTES is cut to that size; to get all of a
     * large body, save the response as a file. A body saved as a file, or
     * one that is not text (an image, a zip), comes back as file instead,
     * with no body.
     *
     * @return array{status: int, ok: bool, headers: array<string, string>, body: mixed, file: array<string, mixed>|null}
     */
    protected function responseOutput(NodeContext $context, Response $response, string $url, ?string $download): array
    {
        $headers = array_map(fn (array $values) => implode(', ', $values), $response->headers());
        $base = ['status' => $response->status(), 'ok' => $response->successful(), 'headers' => $headers];
        $name = $this->fileName($response, $url);
        $mime = trim(Str::before((string) $response->header('Content-Type'), ';')) ?: null;

        if ($download !== null) {
            return [...$base, 'body' => null, 'file' => $context->storeFilePath($download, $name, $mime)];
        }

        $raw = $response->body();

        if ($raw !== '' && ! mb_check_encoding($raw, 'UTF-8')) {
            return [...$base, 'body' => null, 'file' => $context->storeFile($raw, $name, $mime)];
        }

        $isJson = Str::contains((string) $response->header('Content-Type'), 'json');
        $body = $isJson ? ($response->json() ?? $raw) : $raw;

        if (is_string($body) && strlen($body) > self::MAX_BODY_BYTES) {
            $body = substr($body, 0, self::MAX_BODY_BYTES);
        }

        return [...$base, 'body' => $body, 'file' => null];
    }

    /**
     * The name a download is saved under: the one the server suggests, else
     * the last part of the URL's path.
     */
    protected function fileName(Response $response, string $url): string
    {
        $disposition = (string) $response->header('Content-Disposition');

        if (preg_match("/filename\*=(?:UTF-8'')?([^;]+)/i", $disposition, $match) || preg_match('/filename="?([^";]+)"?/i', $disposition, $match)) {
            return rawurldecode(trim($match[1], " \"'"));
        }

        return basename((string) parse_url($url, PHP_URL_PATH)) ?: 'download';
    }

    /**
     * A file as the whole request body, sent with its own content type
     * unless the node sets one.
     *
     * @return array<string, mixed>|NodeResult
     */
    protected function fileBody(NodeContext $context): array|NodeResult
    {
        try {
            $file = $context->files($context->input('file'))[0] ?? throw new RuntimeException(__('run_files.not_a_file'));
        } catch (RuntimeException $e) {
            return NodeResult::fail($e->getMessage(), retryable: false);
        }

        $headers = array_change_key_case(array_filter((array) $context->input('headers', [])), CASE_LOWER);

        return [
            'body' => app(WorkflowFiles::class)->readStream($file),
            'headers' => isset($headers['content-type']) ? [] : ['Content-Type' => $file->mime],
        ];
    }

    /**
     * Form fields, sent as a multipart upload when any of them is a file.
     *
     * @return array<string, mixed>|NodeResult
     */
    protected function formBody(NodeContext $context): array|NodeResult
    {
        $fields = array_filter((array) $context->input('form', []), fn ($value, $key) => $key !== '', ARRAY_FILTER_USE_BOTH);

        if (! array_any($fields, fn (mixed $value) => WorkflowFiles::isReference($value))) {
            return ['form_params' => $fields];
        }

        $parts = [];

        foreach ($fields as $name => $value) {
            if (! WorkflowFiles::isReference($value)) {
                $parts[] = ['name' => (string) $name, 'contents' => is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value)];

                continue;
            }

            $file = $context->file($value);

            if ($file === null) {
                return NodeResult::fail(__('run_files.file_not_found'), retryable: false);
            }

            $parts[] = ['name' => (string) $name, 'contents' => app(WorkflowFiles::class)->readStream($file), 'filename' => $file->name, 'headers' => ['Content-Type' => $file->mime]];
        }

        return ['multipart' => $parts];
    }
}
