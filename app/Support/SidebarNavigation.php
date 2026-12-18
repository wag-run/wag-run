<?php

namespace App\Support;

use App\Enums\OrgRole;
use App\Enums\WorkspacePermission;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Request;

/**
 * What the app's sidebar shows the signed-in person: the workspace they're
 * in, the workspaces they can switch to (grouped by organization when
 * they're in several, or have accounts elsewhere at this email) and the
 * workspace's pages they may open. Shared with every React page.
 *
 * Settings is one item for its tabs ({@see WorkspaceSettingsTabs}): it shows
 * when the person may see any of them, opens the first, and is current on
 * each.
 */
class SidebarNavigation
{
    /**
     * The workspace pages, in sidebar order: route name, the routes that mark it
     * current, icon, label key and the permission it needs (none: everyone).
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: ?WorkspacePermission}>
     */
    protected const PAGES = [
        ['workspaces.show', 'workspaces.show', 'home', 'navigation.overview', null],
        ['workspaces.workflows', 'workspaces.workflows*', 'share', 'common.workflows', WorkspacePermission::ViewWorkflows],
        ['workspaces.executions', 'workspaces.executions*', 'play-circle', 'common.runs', WorkspacePermission::ViewExecutions],
        ['workspaces.data-store', 'workspaces.data-store', 'circle-stack', 'common.data_store', WorkspacePermission::ViewDataStore],
        ['workspaces.secrets', 'workspaces.secrets', 'lock-closed', 'common.secrets', WorkspacePermission::ViewSecrets],
        ['workspaces.credentials', 'workspaces.credentials', 'key', 'common.credentials', WorkspacePermission::ViewCredentials],
        ['workspaces.settings', 'workspaces.settings', 'cog-6-tooth', 'common.settings', null],
        ['workspaces.audit', 'workspaces.audit', 'clipboard-document-list', 'common.audit_log', WorkspacePermission::ViewAuditLog],
    ];

    public function __construct(protected Request $request, protected WorkspaceSettingsTabs $settingsTabs) {}

    /**
     * @return array{
     *     workspace: array{name: string, initials: string, url: string}|null,
     *     switcher: array<string, mixed>|null,
     *     pages: list<array{name: string, label: string, icon: string, url: string, current: bool}>,
     * }
     */
    public function toArray(User $user): array
    {
        $organization = Organization::current();
        $workspace = $this->activeWorkspace($user, $organization);

        return [
            'workspace' => $workspace ? [
                'name' => $workspace->name,
                'initials' => $workspace->initials(),
                'url' => route('workspaces.show', $workspace),
            ] : null,
            'switcher' => $this->switcher($user, $organization, $workspace),
            'pages' => $workspace ? $this->pages($user, $workspace) : [],
        ];
    }

    protected function activeWorkspace(User $user, ?Organization $organization): ?Workspace
    {
        $routeWorkspace = $this->request->route('workspace');
        $workspace = $routeWorkspace instanceof Workspace ? $routeWorkspace : $user->currentWorkspace;

        if (! $workspace || $workspace->organization_id !== $organization?->id) {
            return null;
        }

        return $user->roleIn($workspace) ? $workspace : null;
    }

    /**
     * @return list<array{name: string, label: string, icon: string, url: string, current: bool}>
     */
    protected function pages(User $user, Workspace $workspace): array
    {
        $role = $user->roleIn($workspace);
        $pages = [];

        foreach (self::PAGES as [$route, $currentWhen, $icon, $label, $permission]) {
            if ($permission !== null && ! $role?->can($permission)) {
                continue;
            }

            $url = route($route, $workspace);
            $current = $this->request->routeIs($currentWhen);

            if ($route === 'workspaces.settings') {
                $tabs = $this->settingsTabs->for($user, $workspace);

                if ($tabs === []) {
                    continue;
                }

                $url = $tabs[0]['url'];
                $current = in_array(true, array_column($tabs, 'current'), true);
            }

            $pages[] = [
                'name' => $route,
                'label' => __($label),
                'icon' => $icon,
                'url' => $url,
                'current' => $current,
            ];
        }

        return $pages;
    }

    /**
     * The workspace switcher's menu, or null when there's nothing to switch
     * to. One group per organization when the person is in several, or has
     * other accounts at this email; otherwise one plain list.
     *
     * @return array<string, mixed>|null
     */
    protected function switcher(User $user, ?Organization $current, ?Workspace $active): ?array
    {
        $switchable = $user->accessibleWorkspaces();
        $organizations = $user->organizations()->wherePivotNull('deactivated_at')->orderBy('name')->get();
        $memberships = OrganizationMembership::query()->where('user_id', $user->id)->get()->keyBy('organization_id');
        $otherAccounts = $user->otherAccountOrganizations();
        $grouped = $organizations->count() > 1 || $otherAccounts->isNotEmpty();

        if ($switchable->isEmpty() && ! $grouped) {
            return null;
        }

        $item = fn (Workspace $workspace): array => [
            'id' => $workspace->id,
            'name' => $workspace->name,
            'url' => route('workspaces.show', $workspace),
            'current' => (bool) $active?->is($workspace),
        ];

        if (! $grouped) {
            return [
                'grouped' => false,
                'workspaces' => $switchable->map($item)->values()->all(),
                'manageUrl' => $user->isOrgAdmin() ? route('admin.workspaces') : null,
            ];
        }

        return [
            'grouped' => true,
            'organizations' => $organizations->map(function (Organization $organization) use ($user, $current, $switchable, $item, $memberships): array {
                $isCurrent = (bool) $current?->is($organization);
                $workspaces = $isCurrent ? $switchable : $user->accessibleWorkspacesIn($organization);

                return [
                    'id' => $organization->id,
                    'name' => $organization->name,
                    'current' => $isCurrent,
                    'workspaces' => $workspaces->map($item)->values()->all(),
                    'switchUrl' => route('organizations.switch', $organization),
                    'isAdmin' => $memberships->get($organization->id)?->role === OrgRole::Admin,
                    'manageUrl' => route('admin.workspaces'),
                ];
            })->values()->all(),
            'otherAccounts' => $otherAccounts->map(fn (array $other): array => [
                'id' => $other['organization']->id,
                'name' => $other['organization']->name,
                'signInUrl' => route('organizations.sign-in', $other['organization']),
            ])->values()->all(),
        ];
    }
}
