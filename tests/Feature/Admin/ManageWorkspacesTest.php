<?php

namespace Tests\Feature\Admin;

use App\Enums\WorkspaceRole;
use App\Models\AuditLog;
use App\Models\Secret;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ManageWorkspacesTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['admin.workspaces'])]
    #[TestWith(['admin.users'])]
    #[TestWith(['admin.settings'])]
    #[TestWith(['admin.email'])]
    #[TestWith(['admin.audit'])]
    public function test_forbids_org_members_from_admin_pages(string $route): void
    {
        $workspace = Workspace::factory()->create();
        $workspaceAdmin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($workspaceAdmin)->get(route($route))->assertForbidden();
    }

    public function test_org_admin_creates_renames_and_deletes_a_workspace(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->post(route('admin.workspaces.store'), ['name' => 'Platform Ops'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.variant', 'success');
        $workspace = Workspace::firstWhere('name', 'Platform Ops');
        $this->assertMatchesRegularExpression('/^platform-ops-[a-z0-9]{6}$/', $workspace->slug);
        $this->assertSame($this->organization()->id, $workspace->organization_id);

        $this->actingAs($admin)->put(route('admin.workspaces.update', $workspace->id), ['name' => 'Platform'])->assertSessionHasNoErrors();
        $this->assertMatchesRegularExpression('/^platform-[a-z0-9]{6}$/', $workspace->fresh()->slug);

        Secret::factory()->for($workspace)->create();
        $this->actingAs($admin)->delete(route('admin.workspaces.destroy', $workspace->id))->assertSessionHasNoErrors();
        $this->assertModelMissing($workspace);
        $this->assertDatabaseCount('secrets', 0);

        $this->assertSame(
            ['workspace.created', 'workspace.renamed', 'workspace.deleted'],
            AuditLog::query()->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_the_roll_up_counts_link_to_the_workspace_pages(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $workspace = Workspace::factory()->create();

        $this->actingAs($admin)->get(route('admin.workspaces'))->assertInertia(fn (Assert $page) => $page
            ->component('admin/workspaces')
            ->where('workspaces.0.id', $workspace->id)
            ->where('workspaces.0.members.url', route('workspaces.members', $workspace))
            ->where('workspaces.0.storeEntries.url', route('workspaces.data-store', $workspace))
            ->where('workspaces.0.secrets.url', route('workspaces.secrets', $workspace))
            ->where('workspaces.0.credentials.url', route('workspaces.credentials', $workspace)));
    }

    public function test_slugs_stay_unique_for_duplicate_names(): void
    {
        $first = Workspace::factory()->create(['name' => 'Sales']);
        $second = Workspace::factory()->create(['name' => 'Sales']);

        $this->assertMatchesRegularExpression('/^sales-[a-z0-9]{6}$/', $first->slug);
        $this->assertMatchesRegularExpression('/^sales-[a-z0-9]{6}$/', $second->slug);
        $this->assertNotSame($first->slug, $second->slug);
    }

    public function test_a_long_or_symbol_only_name_still_gets_a_short_slug(): void
    {
        $long = Workspace::factory()->create(['name' => str_repeat('Analytical engine ', 10)]);
        $symbols = Workspace::factory()->create(['name' => '!!!']);

        $this->assertLessThanOrEqual(47, strlen($long->slug));
        $this->assertMatchesRegularExpression('/^analytical-engine-.*[a-z0-9]-[a-z0-9]{6}$/', $long->slug);
        $this->assertMatchesRegularExpression('/^workspace-[a-z0-9]{6}$/', $symbols->slug);
    }
}
