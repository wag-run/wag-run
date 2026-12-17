<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The preferences pages' shared frame: their tab title and the links in
 * their side menu, which leaves out Security when the person has no
 * password to manage, and MCP servers when the install turned its own off.
 */
abstract class SettingsController extends Controller
{
    /**
     * @param  array<string, mixed>  $props
     */
    protected function render(string $component, string $title, array $props = []): Response
    {
        return Inertia::render($component, [
            'title' => $title,
            'settingsLinks' => $this->links(),
            ...$props,
        ]);
    }

    /**
     * Whether the person can manage a password and two-factor here: not when
     * their organization signs everyone in through its provider, nor for an
     * account the organization manages.
     */
    protected function canManagePassword(): bool
    {
        return (Organization::current()->password_sign_in ?? true) && ! Auth::user()->isManaged();
    }

    /**
     * @return list<array{label: string, url: string, current: bool}>
     */
    private function links(): array
    {
        $links = [
            ['profile.edit', __('common.profile')],
            ...($this->canManagePassword() ? [['security.edit', __('settings.layout.security')]] : []),
            ['appearance.edit', __('common.appearance')],
            ['notifications.edit', __('common.notifications')],
            ['api-tokens.edit', __('settings.layout.api_tokens')],
            ...(config('services.mcp_server_enabled') ? [['mcp-servers.edit', __('settings.layout.mcp_servers')]] : []),
        ];

        return array_map(fn (array $link): array => [
            'label' => $link[1],
            'url' => route($link[0]),
            'current' => request()->routeIs($link[0]),
        ], $links);
    }
}
