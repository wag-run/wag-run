<?php

namespace Tests\Feature\Workspaces;

use App\Enums\OrgRole;
use App\Enums\WorkspaceRole;
use App\Models\Invitation;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\InvitationNotification;
use App\Services\Invitations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MembersTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_grants_an_existing_user_access_with_a_role(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        $colleague = User::factory()->orgMember()->create(['email' => 'colleague@example.com']);

        $this->actingAs($admin)
            ->post(route('workspaces.members.store', $workspace), ['email' => 'Colleague@Example.com', 'role' => 'editor'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.variant', 'success');

        $this->assertArrayNotHasKey('inviteLink', session(SessionKey::FLASH_DATA, []));

        $this->assertSame(WorkspaceRole::Editor, $colleague->roleIn($workspace));
        $this->assertDatabaseHas('audit_logs', ['action' => 'member.added', 'subject_id' => $colleague->id, 'workspace_id' => $workspace->id]);
    }

    public function test_a_member_whose_email_is_unverified_is_not_given_the_role(): void
    {
        Notification::fake();
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        $squatter = User::factory()->orgMember()->unverified()->create(['email' => 'colleague@example.com']);

        $this->actingAs($admin)->post(route('workspaces.members.store', $workspace), ['email' => 'colleague@example.com', 'role' => 'admin']);

        $this->assertNull($squatter->roleIn($workspace));
    }

    public function test_admin_invites_someone_without_an_account(): void
    {
        Notification::fake();
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->post(route('workspaces.members.store', $workspace), ['email' => 'new@example.com', 'role' => 'viewer'])
            ->assertSessionHasNoErrors();

        $invitation = Invitation::firstWhere('email', 'new@example.com');

        $this->assertSame($workspace->id, $invitation->workspace_id);
        $this->assertSame(WorkspaceRole::Viewer, $invitation->workspace_role);
        $this->assertSame(OrgRole::Member, $invitation->org_role);
        $this->assertStringStartsWith(url('invitations').'/', session(SessionKey::FLASH_DATA)['inviteLink']);
        Notification::assertSentTo(new AnonymousNotifiable, InvitationNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'new@example.com');
    }

    public function test_someone_with_an_account_in_another_organization_is_invited_not_added(): void
    {
        Notification::fake();
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        $stranger = User::factory()->create(['name' => 'Elsewhere Person', 'email' => 'elsewhere@example.com']);
        $stranger->organizations()->attach(Organization::factory()->create(), ['role' => OrgRole::Admin->value]);

        $this->actingAs($admin)
            ->post(route('workspaces.members.store', $workspace), ['email' => 'elsewhere@example.com', 'role' => 'editor'])
            ->assertSessionHasNoErrors();

        $this->assertNull($stranger->roleIn($workspace));
        $this->assertFalse($stranger->organizations()->whereKey($workspace->organization_id)->exists());
        $this->assertNotNull(session(SessionKey::FLASH_DATA)['inviteLink'] ?? null);
        $this->assertSame($workspace->id, Invitation::firstWhere('email', 'elsewhere@example.com')->workspace_id);
        $this->assertStringNotContainsString('Elsewhere Person', json_encode(session(SessionKey::FLASH_DATA)));

        $this->actingAs($admin)
            ->get(route('workspaces.members', $workspace))
            ->assertDontSee('Elsewhere Person');
    }

    public function test_admin_changes_a_role_and_removes_a_member(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        $member = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();

        $this->actingAs($admin)
            ->get(route('workspaces.members', $workspace))
            ->assertInertia(fn (Assert $page) => $page->component('workspaces/members')
                ->where('canManage', true)
                ->where('members', fn ($members) => collect($members)->pluck('name')->sort()->values()->all() === collect([$admin->name, $member->name])->sort()->values()->all()));

        $this->patch(route('workspaces.members.update', [$workspace, $member->id]), ['role' => 'editor'])->assertSessionHasNoErrors();
        $this->assertSame(WorkspaceRole::Editor, $member->roleIn($workspace));
        $this->assertDatabaseHas('audit_logs', ['action' => 'member.role_changed', 'subject_id' => $member->id]);

        $this->delete(route('workspaces.members.destroy', [$workspace, $member->id]))->assertSessionHasNoErrors();
        $this->assertNull($member->roleIn($workspace));
        $this->assertDatabaseHas('audit_logs', ['action' => 'member.removed', 'subject_id' => $member->id]);
    }

    public function test_editor_cannot_manage_members(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $other = User::factory()->orgMember()->create();
        Notification::fake();
        [$invitation] = app(Invitations::class)->invite($workspace->organization, 'pending@example.com', $viewer, workspace: $workspace);

        $this->actingAs($editor)
            ->get(route('workspaces.members', $workspace))
            ->assertInertia(fn (Assert $page) => $page->where('canManage', false)->where('invitations', []));

        $this->actingAs($editor)
            ->post(route('workspaces.members.store', $workspace), ['email' => $other->email, 'role' => 'editor'])
            ->assertForbidden();

        $this->actingAs($editor)
            ->patch(route('workspaces.members.update', [$workspace, $editor->id]), ['role' => 'admin'])
            ->assertForbidden();

        $this->actingAs($editor)
            ->delete(route('workspaces.members.destroy', [$workspace, $viewer->id]))
            ->assertForbidden();

        $this->actingAs($editor)
            ->delete(route('workspaces.members.invitations.destroy', [$workspace, $invitation->id]))
            ->assertForbidden();

        $this->assertNull($other->roleIn($workspace));
        $this->assertSame(WorkspaceRole::Editor, $editor->roleIn($workspace));
        $this->assertSame(WorkspaceRole::Viewer, $viewer->roleIn($workspace));
        $this->assertModelExists($invitation);
    }
}
