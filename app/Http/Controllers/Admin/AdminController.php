<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Org settings pages' shared frame: their tab title and the row of tabs
 * across the top, with the audit log link at its end. Every action checks
 * org-admin itself, as the Livewire components did, on top of the route's
 * can:org-admin.
 */
abstract class AdminController extends Controller
{
    /**
     * @param  array<string, mixed>  $props
     */
    protected function render(string $component, string $title, array $props = []): Response
    {
        return Inertia::render($component, [
            'title' => $title,
            'orgSettings' => [
                'tabs' => $this->tabs(),
                'auditUrl' => route('admin.audit'),
            ],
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
    private function tabs(): array
    {
        $tabs = [
            ['admin.workspaces', __('common.workspaces')],
            ['admin.users', __('common.users')],
            ['admin.sign-in-providers', __('admin.sign_in_providers.title')],
            ['admin.email', __('admin.email.title')],
            ['admin.custom-nodes', __('admin.custom_nodes.title')],
            ['admin.masking', __('admin.masking.title')],
            ['admin.settings', __('admin.settings.title')],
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
