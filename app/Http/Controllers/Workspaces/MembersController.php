<?php

namespace App\Http\Controllers\Workspaces;

use App\Enums\WorkspaceRole;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Invitations;
use App\Services\WorkspaceManager;
use App\Support\WorkspaceSettingsTabs;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Members tab of a workspace's Settings: who can use the workspace,
 * their roles, and the invitations still waiting to be accepted.
 */
class MembersController extends Controller
{
    public function index(Request $request, Workspace $workspace, WorkspaceSettingsTabs $tabs): Response
    {
        $canManage = $request->user()->can('manage-members', $workspace);
        $memberships = WorkspaceMembership::query()->where('workspace_id', $workspace->id)->get()->keyBy('user_id');

        return Inertia::render('workspaces/members', [
            'title' => __('common.members').' · '.$workspace->name,
            'settingsFrame' => $tabs->frame($request->user(), $workspace),
            'canManage' => $canManage,
            'roles' => collect(WorkspaceRole::cases())
                ->map(fn (WorkspaceRole $role): array => ['value' => $role->value, 'label' => $role->label()])
                ->values(),
            'members' => $workspace->members()->orderBy('name')->get()->map(fn (User $member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'role' => $memberships->get($member->id)?->role->value,
                'roleLabel' => $memberships->get($member->id)?->role->label(),
                'updateUrl' => route('workspaces.members.update', [$workspace, $member->id]),
                'removeUrl' => route('workspaces.members.destroy', [$workspace, $member->id]),
            ])->values(),
            'invitations' => $canManage
                ? $workspace->invitations()->pending()->latest()->get()->map(fn (Invitation $invitation): array => [
                    'id' => $invitation->id,
                    'email' => $invitation->email,
                    'roleLabel' => $invitation->workspace_role?->label(),
                    'expires' => $invitation->expires_at->diffForHumans(),
                    'revokeUrl' => route('workspaces.members.invitations.destroy', [$workspace, $invitation->id]),
                ])->values()
                : [],
            'storeUrl' => route('workspaces.members.store', $workspace),
        ]);
    }

    /**
     * Add someone already in the organization straight away. Anyone else,
     * with an account elsewhere or none, gets an invitation, so this never
     * reveals whether an email has an account. The invitation link is shown
     * once, as flash data.
     */
    public function store(Request $request, Workspace $workspace, WorkspaceManager $workspaces, Invitations $invitations): RedirectResponse
    {
        Gate::authorize('manage-members', $workspace);

        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::enum(WorkspaceRole::class)],
        ]);

        $role = WorkspaceRole::from($validated['role']);
        // Only an account that has verified the address is its owner; anyone
        // else gets an invitation sent there, like someone outside the org.
        $user = User::query()
            ->withEmail($validated['email'])
            ->whereNotNull('email_verified_at')
            ->whereHas('organizations', fn ($query) => $query->whereKey($workspace->organization_id))
            ->first();

        if ($user) {
            $workspaces->addMember($workspace, $user, $role);
            Inertia::flash('toast', ['text' => __('workspaces.members.name_now_has_access_as', ['name' => $user->name, 'role' => $role->label()]), 'variant' => 'success']);
        } else {
            [, $token] = $invitations->invite($workspace->organization, $validated['email'], $request->user(), workspace: $workspace, workspaceRole: $role);
            Inertia::flash('inviteLink', route('invitations.show', $token));
            Inertia::flash('toast', ['text' => __('workspaces.members.invitation_sent_to_email', ['email' => $validated['email']]), 'variant' => 'success']);
        }

        return back();
    }

    public function update(Request $request, Workspace $workspace, string $member, WorkspaceManager $workspaces): RedirectResponse
    {
        Gate::authorize('manage-members', $workspace);

        $validated = $request->validate(['role' => ['required', Rule::enum(WorkspaceRole::class)]]);

        $user = $workspace->members()->findOrFail($member);
        $workspaces->changeRole($workspace, $user, WorkspaceRole::from($validated['role']));

        Inertia::flash('toast', ['text' => __('workspaces.members.role_updated')]);

        return back();
    }

    public function destroy(Workspace $workspace, string $member, WorkspaceManager $workspaces): RedirectResponse
    {
        Gate::authorize('manage-members', $workspace);

        $user = $workspace->members()->findOrFail($member);
        $workspaces->removeMember($workspace, $user);

        Inertia::flash('toast', ['text' => __('workspaces.members.member_removed')]);

        return back();
    }

    public function revokeInvitation(Workspace $workspace, string $invitation, Invitations $invitations): RedirectResponse
    {
        Gate::authorize('manage-members', $workspace);

        $invitations->revoke($workspace->invitations()->findOrFail($invitation));

        Inertia::flash('toast', ['text' => __('common.invitation_revoked')]);

        return back();
    }
}
