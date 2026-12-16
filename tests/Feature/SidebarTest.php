<?php

namespace Tests\Feature;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SidebarTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sidebar_shows_the_workspace_and_its_initials(): void
    {
        $workspace = Workspace::factory()->create(['name' => 'Acme Ops']);
        $user = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();

        $this->actingAs($user)
            ->get(route('workspaces.show', $workspace))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sidebar.workspace.name', 'Acme Ops')
                ->where('sidebar.workspace.initials', 'AO')
                ->where('sidebar.workspace.url', route('workspaces.show', $workspace)));
    }
}
