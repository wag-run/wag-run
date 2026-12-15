<?php

namespace App\Engine\Search;

use Illuminate\Http\Client\PendingRequest;

/**
 * The Perplexity Search API: ranked web results with snippets.
 */
class Perplexity implements SearchProvider
{
    public static function key(): string
    {
        return 'perplexity';
    }

    public function label(): string
    {
        return 'Perplexity';
    }

    public function requiresKey(): bool
    {
        return true;
    }

    public function search(PendingRequest $http, string $query, int $limit, ?string $apiKey): array
    {
        $response = $http->withToken((string) $apiKey)->post('https://api.perplexity.ai/search', [
            'query' => $query,
            'max_results' => min($limit, 20),
        ]);

        if ($failure = SearchFailed::unlessSuccessful($this->label(), $response)) {
            throw $failure;
        }

        $results = [];

        foreach ((array) $response->json('results', []) as $result) {
            if (is_array($result) && filled($result['url'] ?? null)) {
                $results[] = [
                    'title' => (string) ($result['title'] ?? $result['url']),
                    'url' => (string) $result['url'],
                    'snippet' => (string) ($result['snippet'] ?? ''),
                ];
            }
        }

        return ['answer' => null, 'results' => array_slice($results, 0, $limit)];
    }
}
