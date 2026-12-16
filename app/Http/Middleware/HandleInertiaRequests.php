<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * Prototype: serves the React pages under /w/{workspace}/react inside the
 * app's Blade sidebar, and shares the language strings they read through
 * the React __() helper, so UI text stays in lang/en/*.php.
 */
class HandleInertiaRequests extends Middleware
{
    /**
     * @var string
     */
    protected $rootView = 'inertia';

    /**
     * The lang files the React pages read from.
     *
     * @var list<string>
     */
    protected array $translationGroups = ['common', 'workflows', 'prototype'];

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'translations' => fn (): array => collect($this->translationGroups)
                ->mapWithKeys(fn (string $group): array => [$group => trans($group)])
                ->all(),
            'flash' => fn (): array => array_filter([
                'toast' => $request->session()->get('toast'),
                'error' => $request->session()->get('error'),
                'added' => $request->session()->get('added'),
            ]),
        ];
    }
}
