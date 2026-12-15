<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\Search\SearchFailed;
use App\Engine\Search\SearchProvider;
use App\Engine\Search\SearchProviders;
use App\Enums\NodeKind;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Searches the web through one of several search services, each behind
 * {@see SearchProvider}, and returns the results in one
 * shape whichever service answered.
 */
class WebSearch extends Node
{
    public const DEFAULT_LIMIT = 5;

    public const MAX_LIMIT = 20;

    public static function type(): string
    {
        return 'core.web_search';
    }

    public function label(): string
    {
        return __('nodes.web_search.web_search');
    }

    public function description(): string
    {
        return __('nodes.web_search.searches_the_web_and_returns');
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
        return 'magnifying-glass';
    }

    public function timeout(): int
    {
        return 120;
    }

    public function inputs(): array
    {
        return [
            new Field('provider', __('common.provider'), Field::SELECT, required: true, default: 'duckduckgo', options: SearchProviders::options(), description: __('nodes.web_search.provider_help')),
            new Field('credential', __('nodes.web_search.search_api_key'), Field::CREDENTIAL, credentialTypes: ['search_api_key'], visibleWhen: ['provider' => SearchProviders::keyed()]),
            new Field('query', __('nodes.web_search.query'), Field::TEXT, required: true, templated: true),
            new Field('max_results', __('nodes.web_search.max_results'), Field::NUMBER, default: self::DEFAULT_LIMIT),
            new Field('timeout', __('common.timeout_seconds'), Field::NUMBER, default: 30),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('results', __('nodes.web_search.results'), 'array', __('nodes.web_search.results_help'), children: [
                new Output('title', __('nodes.web_search.title'), 'string'),
                new Output('url', __('nodes.web_search.url'), 'string'),
                new Output('snippet', __('nodes.web_search.snippet'), 'string'),
            ]),
            new Output('count', __('nodes.web_search.count'), 'number'),
            new Output('answer', __('nodes.web_search.answer'), 'string', __('nodes.web_search.answer_help')),
        ];
    }

    public function execute(NodeContext $context): NodeResult
    {
        $provider = SearchProviders::find((string) $context->input('provider', 'duckduckgo'));

        if (! $provider) {
            return NodeResult::fail(__('nodes.web_search.unsupported_provider', ['provider' => (string) $context->input('provider')]), retryable: false);
        }

        $query = trim((string) $context->input('query'));

        if ($query === '') {
            return NodeResult::fail(__('nodes.web_search.enter_a_query'), retryable: false);
        }

        $apiKey = null;

        if ($provider->requiresKey()) {
            $credential = $context->credential($context->input('credential'));
            $apiKey = $credential?->type === 'search_api_key' ? (string) ($credential->config['api_key'] ?? '') : '';

            if ($apiKey === '') {
                return NodeResult::fail(__('nodes.web_search.choose_a_search_api_key', ['provider' => $provider->label()]), retryable: false);
            }
        }

        $limit = max(1, min(self::MAX_LIMIT, (int) $context->input('max_results', self::DEFAULT_LIMIT)));
        $http = Http::guarded($context->workspace())->timeout(max(1, min(120, (int) $context->input('timeout', 30))));

        try {
            $response = $provider->search($http, $query, $limit, $apiKey);
        } catch (ConnectionException $e) {
            return NodeResult::fail(__('nodes.web_search.connection_failed', ['service' => $provider->label(), 'message' => $e->getMessage()]));
        } catch (SearchFailed $e) {
            return NodeResult::fail($e->getMessage(), retryable: $e->retryable);
        }

        return NodeResult::complete([
            'results' => $response['results'],
            'count' => count($response['results']),
            'answer' => $response['answer'],
        ]);
    }
}
