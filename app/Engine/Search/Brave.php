<?php

namespace App\Engine\Search;

use Illuminate\Http\Client\PendingRequest;

/**
 * The Brave Search API's web search.
 */
class Brave implements SearchProvider
{
    public static function key(): string
    {
        return 'brave';
    }

    public function label(): string
    {
        return 'Brave Search';
    }

    public function requiresKey(): bool
    {
        return true;
    }

    public function search(PendingRequest $http, string $query, int $limit, ?string $apiKey): array
    {
        $response = $http
            ->withHeaders(['X-Subscription-Token' => (string) $apiKey, 'Accept' => 'application/json'])
            ->get('https://api.search.brave.com/res/v1/web/search', ['q' => $query, 'count' => min($limit, 20)]);

        if ($failure = SearchFailed::unlessSuccessful($this->label(), $response)) {
            throw $failure;
        }

        $results = [];

        foreach ((array) $response->json('web.results', []) as $result) {
            if (is_array($result) && filled($result['url'] ?? null)) {
                $results[] = [
                    'title' => (string) ($result['title'] ?? $result['url']),
                    'url' => (string) $result['url'],
                    'snippet' => strip_tags((string) ($result['description'] ?? '')),
                ];
            }
        }

        return ['answer' => null, 'results' => array_slice($results, 0, $limit)];
    }
}
