<?php

namespace App\Engine\Search;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Str;

/**
 * DuckDuckGo's Instant Answer API. It has no key, but it isn't a full web
 * search: it answers with a summary and related topics for well-known
 * subjects, and nothing for most queries.
 */
class DuckDuckGo implements SearchProvider
{
    public static function key(): string
    {
        return 'duckduckgo';
    }

    public function label(): string
    {
        return 'DuckDuckGo';
    }

    public function requiresKey(): bool
    {
        return false;
    }

    public function search(PendingRequest $http, string $query, int $limit, ?string $apiKey): array
    {
        $response = $http->get('https://api.duckduckgo.com/', [
            'q' => $query,
            'format' => 'json',
            'no_html' => 1,
            'skip_disambig' => 1,
            't' => 'wag.run',
        ]);

        if ($failure = SearchFailed::unlessSuccessful($this->label(), $response)) {
            throw $failure;
        }

        $body = json_decode($response->body(), true);

        if (! is_array($body)) {
            throw new SearchFailed(__('nodes.web_search.service_returned_unreadable', ['service' => $this->label()]), retryable: true);
        }

        $results = [];

        if (filled($body['AbstractURL'] ?? null) && filled($body['AbstractText'] ?? null)) {
            $results[] = [
                'title' => (string) ($body['Heading'] ?? $body['AbstractURL']),
                'url' => (string) $body['AbstractURL'],
                'snippet' => (string) $body['AbstractText'],
            ];
        }

        foreach ($this->topics($body['RelatedTopics'] ?? []) as $topic) {
            $text = (string) $topic['Text'];

            $results[] = [
                'title' => Str::before($text, ' - '),
                'url' => (string) $topic['FirstURL'],
                'snippet' => $text,
            ];
        }

        $answer = (string) ($body['Answer'] ?? '') ?: (string) ($body['AbstractText'] ?? '');

        return [
            'answer' => $answer === '' ? null : $answer,
            'results' => array_slice($results, 0, $limit),
        ];
    }

    /**
     * The related topics with a link, flattening the groups some of them are
     * nested in.
     *
     * @return list<array<string, mixed>>
     */
    protected function topics(mixed $topics): array
    {
        $flat = [];

        foreach (is_array($topics) ? $topics : [] as $topic) {
            if (! is_array($topic)) {
                continue;
            }

            if (isset($topic['Topics'])) {
                array_push($flat, ...$this->topics($topic['Topics']));
            } elseif (filled($topic['FirstURL'] ?? null) && filled($topic['Text'] ?? null)) {
                $flat[] = $topic;
            }
        }

        return $flat;
    }
}
