<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Org settings pages' shared frame: their tab title and the row of tabs
 * across the top, with the audit log link at its end. Every action checks
 * org-admin itself, on top of the route's can:org-admin.
 */
abstract class AdminController extends Controller
{
    /**
     * Tabs a package adds after the app's own: translation keys by route name,
     * so adding one again on the next boot doesn't repeat it.
     *
     * @var array<string, string>
     */
    private static array $addedTabs = [];

    /**
     * Adds a tab to the end of the row, for a package's own Org settings page.
     * The page renders with {@see frame()} as its orgSettings prop.
     */
    public static function addTab(string $routeName, string $labelKey): void
    {
        self::$addedTabs[$routeName] = $labelKey;
    }

    /**
     * The orgSettings prop every Org settings page gets: the tabs, with the
     * current page's marked, and the audit log link.
     *
     * @return array{tabs: list<array{label: string, url: string, current: bool}>, auditUrl: string}
     */
    public static function frame(): array
    {
        return [
            'tabs' => self::tabs(),
            'auditUrl' => route('admin.audit'),
        ];
    }

    /**
     * @param  array<string, mixed>  $props
     */
    protected function render(string $component, string $title, array $props = []): Response
    {
        return Inertia::render($component, [
            'title' => $title,
            'orgSettings' => self::frame(),
            ...$props,
        ]);
    }

    protected function authorizeAdmin(): void
    {
        Gate::authorize('org-admin');
    }

    /**
     * @return list<array{label: string, url: string, current: bool}>
     */
    private static function tabs(): array
    {
        // A package adds its tab when it boots, alongside its route; leave out one whose route isn't there.
        $addedTabs = array_filter(self::$addedTabs, fn (string $routeName): bool => Route::has($routeName), ARRAY_FILTER_USE_KEY);

        $tabs = [
            ['admin.settings', __('admin.settings.title')],
            ['admin.workspaces', __('common.workspaces')],
            ['admin.users', __('common.users')],
            ['admin.sign-in-providers', __('admin.sign_in_providers.title')],
            ['admin.email', __('admin.email.title')],
            ['admin.custom-nodes', __('admin.custom_nodes.title')],
            ['admin.masking', __('admin.masking.title')],
            ...array_map(fn (string $routeName, string $labelKey): array => [$routeName, __($labelKey)], array_keys($addedTabs), $addedTabs),
        ];

        $pageUrl = request()->url();

        return array_map(fn (array $tab): array => [
            'label' => $tab[1],
            'url' => route($tab[0]),
            // A provider's own page is under Sign-in options.
            'current' => $tab[0] === 'admin.sign-in-providers' ? str_starts_with($pageUrl, route($tab[0])) : $pageUrl === route($tab[0]),
        ], $tabs);
    }
}
