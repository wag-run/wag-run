<?php

namespace App\Http\Controllers\Workspaces;

use App\Enums\WorkspacePermission;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A workspace's audit log. Organization admins may also pick the
 * "organization" scope: every entry in the organization, including those
 * that belong to no workspace (sign-ins, users, settings, deleted
 * workspaces).
 */
class AuditController extends Controller
{
    public function __invoke(Request $request, Workspace $workspace): Response
    {
        $user = $request->user();
        $scope = (string) $request->query('scope', '');
        $action = (string) $request->query('action', '');
        $canSeeOrganizationEntries = $user->can('org-admin');

        abort_unless(in_array($scope, ['', 'organization'], true), 404);
        abort_if($scope !== '' && ! $canSeeOrganizationEntries, 403);

        $entries = AuditLog::query()
            ->where('organization_id', $workspace->organization_id)
            ->when($scope === '', fn ($query) => $query->where('workspace_id', $workspace->id))
            ->when($action !== '', fn ($query) => $query->where('action', 'like', $action.'%'))
            ->with(['user', 'workspace'])
            ->latest('id')
            ->paginate(50)
            ->withQueryString();

        $scopeLabel = $scope === 'organization' ? __('workspaces.audit.org_wide') : $workspace->name;

        return Inertia::render('workspaces/audit', [
            'title' => __('common.audit_log').' · '.$scopeLabel,
            'scope' => $scope,
            'action' => $action,
            'scopeLabel' => $scopeLabel,
            'workspaces' => $user->accessibleWorkspaces()
                ->filter(fn (Workspace $option): bool => $user->hasWorkspacePermission($option, WorkspacePermission::ViewAuditLog))
                ->map(fn (Workspace $option): array => [
                    'id' => $option->id,
                    'name' => $option->name,
                    'url' => route('workspaces.audit', [$option, ...array_filter(['action' => $action])]),
                    'current' => $scope === '' && $workspace->is($option),
                ])
                ->values(),
            'organizationUrl' => $canSeeOrganizationEntries
                ? route('workspaces.audit', [$workspace, 'scope' => 'organization', ...array_filter(['action' => $action])])
                : null,
            'actionFilters' => collect($this->actionFilters($scope))
                ->map(fn (string $label, string $prefix): array => ['value' => $prefix, 'label' => $label])
                ->values(),
            'url' => route('workspaces.audit', $workspace),
            'entries' => collect($entries->items())->map(fn (AuditLog $entry): array => [
                'id' => $entry->id,
                'when' => $entry->created_at->diffForHumans(),
                'at' => $entry->created_at->toIso8601String(),
                'who' => $entry->user?->name ?? __('common.system'),
                'action' => Lang::has('audit.actions.'.$entry->action) ? __('audit.actions.'.$entry->action) : $entry->action,
                'color' => str_ends_with($entry->action, 'revealed') ? 'amber' : (str_ends_with($entry->action, 'deleted') || str_ends_with($entry->action, 'removed') ? 'red' : 'zinc'),
                'subject' => $entry->subject_label,
                'workspace' => $entry->workspace?->name ?? ($entry->metadata['workspace'] ?? '—'),
                'details' => collect($entry->metadata ?? [])
                    ->map(fn ($value, $key): string => $key.': '.(is_array($value) ? implode(', ', $value) : $value))
                    ->values(),
            ])->values(),
            'paginator' => [
                'current_page' => $entries->currentPage(),
                'last_page' => $entries->lastPage(),
                'from' => $entries->firstItem(),
                'to' => $entries->lastItem(),
                'total' => $entries->total(),
            ],
        ]);
    }

    /**
     * Action prefixes the filter offers; organization-wide ones only in the
     * organization scope.
     *
     * @return array<string, string>
     */
    private function actionFilters(string $scope): array
    {
        $filters = [
            'workflow' => __('common.workflows'),
            'member' => __('workspaces.audit.membership'),
            'invitation' => __('workspaces.audit.invitations'),
            'secret' => __('common.secrets'),
            'credential' => __('common.credentials'),
            'data_store' => __('common.data_store'),
            'workspace' => __('common.workspaces'),
        ];

        if ($scope === '') {
            return $filters;
        }

        return [
            ...$filters,
            'user' => __('common.users'),
            'auth' => __('workspaces.audit.sign_in'),
            'oidc_provider' => __('common.sign_in_providers'),
            'organization' => __('workspaces.audit.organization_settings'),
        ];
    }
}
