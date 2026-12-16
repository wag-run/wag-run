<?php

namespace App\Http\Controllers\Admin;

use App\Models\Organization;
use App\Notifications\AssignmentNotification;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Org settings › General: the organization's name and its defaults.
 */
class SettingsController extends AdminController
{
    public function edit(): Response
    {
        $organization = Organization::current();

        return $this->render('admin/settings', __('admin.settings.title'), [
            'settings' => [
                'name' => $organization->name,
                'keepForever' => $organization->default_retention_days === null,
                'defaultRetentionDays' => $organization->default_retention_days ?? 30,
                'allowAccountDeletion' => $organization->allow_account_deletion,
                'firstWorkspaces' => $organization->first_workspaces,
                'emailAnswerLinks' => $organization->email_answer_links,
                'maxChainDepth' => $organization->max_chain_depth,
                'maxRunsPerMinute' => $organization->max_runs_per_minute,
            ],
            'answerLinkDays' => AssignmentNotification::LINK_DAYS,
            'updateUrl' => route('admin.settings.update'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorizeAdmin();

        $keepForever = $request->boolean('keepForever');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'defaultRetentionDays' => [$keepForever ? 'nullable' : 'required', 'integer', 'min:1', 'max:3650'],
            'maxChainDepth' => ['required', 'integer', 'min:1', 'max:100'],
            'maxRunsPerMinute' => ['required', 'integer', 'min:1', 'max:10000'],
        ]);

        $organization = Organization::current();
        $organization->fill([
            'name' => $validated['name'],
            'default_retention_days' => $keepForever ? null : (int) $validated['defaultRetentionDays'],
            'allow_account_deletion' => $request->boolean('allowAccountDeletion'),
            'first_workspaces' => $request->boolean('firstWorkspaces'),
            'email_answer_links' => $request->boolean('emailAnswerLinks'),
            'max_chain_depth' => (int) $validated['maxChainDepth'],
            'max_runs_per_minute' => (int) $validated['maxRunsPerMinute'],
        ]);

        if ($organization->isDirty()) {
            $changed = $organization->changedFields();
            $organization->save();
            Audit::record('organization.settings_updated', $organization, metadata: ['changed' => $changed]);
        }

        Inertia::flash('toast', ['text' => __('admin.settings.organization_settings_saved'), 'variant' => 'success']);

        return back();
    }
}
