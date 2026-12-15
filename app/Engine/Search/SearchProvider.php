<?php

namespace App\Engine\Search;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;

/**
 * A web search service the Web search node can ask. To add one, implement
 * this and list the class in {@see SearchProviders::PROVIDERS}.
 *
 * @phpstan-type SearchResult array{title: string, url: string, snippet: string}
 * @phpstan-type SearchResponse array{answer: ?string, results: list<SearchResult>}
 */
interface SearchProvider
{
    /**
     * The value stored in a node's "provider" setting.
     */
    public static function key(): string;

    /**
     * The service's name, as the editor shows it.
     */
    public function label(): string;

    /**
     * Whether searching needs an API key.
     */
    public function requiresKey(): bool;

    /**
     * Search the web and return the results in the order the service ranks
     * them, at most $limit of them. $answer is the service's own summary of
     * them, where it gives one.
     *
     * @param  PendingRequest  $http  a request already guarded against internal addresses and given a timeout
     * @return SearchResponse
     *
     * @throws ConnectionException when the service can't be reached
     * @throws SearchFailed when the service refuses or can't answer
     */
    public function search(PendingRequest $http, string $query, int $limit, ?string $apiKey): array;
}
