<?php

namespace App\Support;

use App\Enums\WorkspacePermission;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Request;

/**
 * The tabs of a workspace's Settings: General and Members, each shown only
 * to people whose role allows it. The sidebar's Settings item opens the
 * first one they may see.
 */
class WorkspaceSettingsTabs
{
    /**
     * Route name, label key and the permission each tab needs, in order.
     *
     * @var list<array{0: string, 1: string, 2: WorkspacePermission}>
     */
    protected const TABS = [
        ['workspaces.settings', 'workspaces.settings.general', WorkspacePermission::ManageSettings],
        ['workspaces.members', 'common.members', WorkspacePermission::ViewMembers],
    ];

    public function __construct(protected Request $request) {}

    /**
     * @return list<array{label: string, url: string, current: bool}>
     */
    public function for(User $user, Workspace $workspace): array
    {
        $role = $user->roleIn($workspace);
        $tabs = [];

        foreach (self::TABS as [$route, $label, $permission]) {
            if (! $role?->can($permission)) {
                continue;
            }

            $tabs[] = [
                'label' => __($label),
                'url' => route($route, $workspace),
                'current' => $this->request->routeIs($route),
            ];
        }

        return $tabs;
    }

    /**
     * What every Settings tab's page gets: the workspace's name and the tabs.
     *
     * @return array{workspaceName: string, tabs: list<array{label: string, url: string, current: bool}>}
     */
    public function frame(User $user, Workspace $workspace): array
    {
        return ['workspaceName' => $workspace->name, 'tabs' => $this->for($user, $workspace)];
    }
}
