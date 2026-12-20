<?php

namespace Tests\Feature\Workspaces;

use App\Enums\WorkspaceRole;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WorkspaceSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_saves_a_normalized_allowlist_and_custom_retention(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->put(route('workspaces.settings.update', $workspace), ['allowlist' => "10.0.0.0/8\n*.Corp.Internal, 10.0.0.0/8", 'customRetention' => true, 'retentionDays' => 7])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.variant', 'success');

        $workspace->refresh();
        $this->assertSame(['10.0.0.0/8', '*.corp.internal'], $workspace->internal_allowlist);
        $this->assertSame(7, $workspace->effectiveRetentionDays());
        $this->assertDatabaseHas('audit_logs', ['action' => 'workspace.settings_updated', 'workspace_id' => $workspace->id]);

        $this->get(route('workspaces.settings', $workspace))
            ->assertInertia(fn (Assert $page) => $page->component('workspaces/settings')
                ->where('allowlist', "10.0.0.0/8\n*.corp.internal")
                ->where('canAllowInternalAddresses', true)
                ->where('customRetention', true)
                ->where('retentionDays', 7));
    }

    public function test_the_hosted_version_offers_no_allowlist_and_saves_none(): void
    {
        config(['app.self_hosted' => false]);
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)->get(route('workspaces.settings', $workspace))
            ->assertInertia(fn (Assert $page) => $page->where('canAllowInternalAddresses', false));

        $this->actingAs($admin)
            ->put(route('workspaces.settings.update', $workspace), ['allowlist' => "169.254.169.254\n10.0.0.0/8", 'customRetention' => true, 'retentionDays' => 7])
            ->assertSessionHasNoErrors();

        $this->assertSame([], $workspace->fresh()->internal_allowlist);
        $this->assertSame(7, $workspace->fresh()->effectiveRetentionDays());
    }

    public function test_rejects_invalid_allowlist_entries_by_name(): void
    {
        $workspace = Workspace::factory()->create(['internal_allowlist' => ['10.0.0.1']]);
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->put(route('workspaces.settings.update', $workspace), ['allowlist' => "10.0.0.0/8\nhttp://bad", 'customRetention' => false])
            ->assertSessionHasErrors(['allowlist' => 'Not a valid host, IP address, or CIDR range: http://bad']);

        $this->assertSame(['10.0.0.1'], $workspace->fresh()->internal_allowlist);
    }

    public function test_retention_falls_back_to_the_organization_default(): void
    {
        Organization::factory()->create(['default_retention_days' => 90]);
        $workspace = Workspace::factory()->create(['retention_days' => 14]);
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->put(route('workspaces.settings.update', $workspace), ['customRetention' => false, 'retentionDays' => 14, 'allowlist' => ''])
            ->assertSessionHasNoErrors();

        $this->assertNull($workspace->fresh()->retention_days);
        $this->assertSame(90, $workspace->fresh()->effectiveRetentionDays());
    }

    public function test_settings_live_in_the_json_column_and_only_changes_are_tracked(): void
    {
        $workspace = Workspace::factory()->create();

        $this->assertNull($workspace->retention_days);
        $this->assertSame([], $workspace->internal_allowlist);

        $workspace->fill(['retention_days' => null, 'internal_allowlist' => []]);
        $this->assertFalse($workspace->isDirty());

        $workspace->fill(['retention_days' => 14]);
        $this->assertSame(['retention_days'], $workspace->changedFields());

        $workspace->save();
        $this->assertSame(['retention_days' => 14], $workspace->fresh()->settings);
    }
}
