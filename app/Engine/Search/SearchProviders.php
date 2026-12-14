<?php

namespace App\Engine\Search;

/**
 * The search services the Web search node offers, by their key.
 */
class SearchProviders
{
    /**
     * @var list<class-string<SearchProvider>>
     */
    public const PROVIDERS = [
        DuckDuckGo::class,
        Perplexity::class,
        Brave::class,
        Tavily::class,
    ];

    public static function find(string $key): ?SearchProvider
    {
        foreach (self::PROVIDERS as $provider) {
            if ($provider::key() === $key) {
                return app($provider);
            }
        }

        return null;
    }

    /**
     * Each service's name, by key.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::PROVIDERS as $provider) {
            $options[$provider::key()] = app($provider)->label();
        }

        return $options;
    }

    /**
     * The keys of the services that need an API key.
     *
     * @return list<string>
     */
    public static function keyed(): array
    {
        return array_values(array_filter(
            array_map(fn (string $provider) => $provider::key(), self::PROVIDERS),
            fn (string $key) => self::find($key)?->requiresKey() === true,
        ));
    }
}
