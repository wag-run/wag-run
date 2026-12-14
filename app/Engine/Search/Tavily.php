<?php

namespace App\Engine\Search;

use Illuminate\Http\Client\PendingRequest;

/**
 * The Tavily Search API, which also writes a short answer from its results.
 */
class Tavily implements SearchProvider
{
    public static function key(): string
    {
        return 'tavily';
    }

    public function label(): string
    {
        return 'Tavily';
    }

    public function requiresKey(): bool
    {
        return true;
    }

    public function search(PendingRequest $http, string $query, int $limit, ?string $apiKey): array
    {
        $response = $http->withToken((string) $apiKey)->post('https://api.tavily.com/search', [
            'query' => $query,
            'max_results' => min($limit, 20),
            'include_answer' => true,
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
                    'snippet' => (string) ($result['content'] ?? ''),
                ];
            }
        }

        $answer = (string) $response->json('answer', '');

        return ['answer' => $answer === '' ? null : $answer, 'results' => array_slice($results, 0, $limit)];
    }
}
