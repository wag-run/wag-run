<?php

namespace App\Http\Controllers\Workspaces;

use App\Http\Controllers\Controller;
use App\Models\Workspace;
use App\Services\WorkspaceManager;
use App\Support\AddressAllowlist;
use App\Support\WorkspaceSettingsTabs;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The General tab of a workspace's Settings: how long its run logs are kept
 * and which internal addresses its HTTP call nodes may reach.
 */
class SettingsController extends Controller
{
    public function edit(Request $request, Workspace $workspace, WorkspaceSettingsTabs $tabs): Response
    {
        $defaultDays = $workspace->organization->default_retention_days;

        return Inertia::render('workspaces/settings', [
            'title' => __('common.settings').' · '.$workspace->name,
            'settingsFrame' => $tabs->frame($request->user(), $workspace),
            'customRetention' => $workspace->retention_days !== null,
            'retentionDays' => $workspace->retention_days ?? $defaultDays,
            'organizationDefaultDays' => $defaultDays,
            'allowlist' => implode("\n", $workspace->internal_allowlist ?? []),
            'canAllowInternalAddresses' => (bool) config('app.self_hosted'),
            'updateUrl' => route('workspaces.settings.update', $workspace),
        ]);
    }

    public function update(Request $request, Workspace $workspace, WorkspaceManager $workspaces): RedirectResponse
    {
        Gate::authorize('manage-settings', $workspace);

        $customRetention = $request->boolean('customRetention');

        $validated = $request->validate([
            'customRetention' => ['boolean'],
            'retentionDays' => [$customRetention ? 'required' : 'nullable', 'integer', 'min:1', 'max:3650'],
            'allowlist' => ['nullable', 'string', 'max:10000'],
        ]);

        // Only a self-hosted install has an allowlist: on the hosted version it
        // would open the provider's own network to whoever signs up.
        $entries = config('app.self_hosted') ? AddressAllowlist::parse((string) ($validated['allowlist'] ?? '')) : [];
        $invalid = array_values(array_filter($entries, fn (string $entry) => ! AddressAllowlist::isValidEntry($entry)));

        if ($invalid !== []) {
            throw ValidationException::withMessages([
                'allowlist' => __('workspaces.settings.not_a_valid_host_ip', ['entries' => implode(', ', $invalid)]),
            ]);
        }

        $workspaces->updateSettings($workspace, $customRetention ? (int) $validated['retentionDays'] : null, $entries);

        Inertia::flash('toast', ['text' => __('workspaces.settings.workspace_settings_saved'), 'variant' => 'success']);

        return back();
    }
}
