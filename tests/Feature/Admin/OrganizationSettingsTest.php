<?php

namespace Tests\Feature\Admin;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationSettingsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * What the General form sends, as the organization's current values with any overrides.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function settingsForm(array $overrides = []): array
    {
        return [
            'name' => $this->organization()->name,
            'keepForever' => false,
            'defaultRetentionDays' => 30,
            'allowAccountDeletion' => true,
            'firstWorkspaces' => true,
            'emailAnswerLinks' => true,
            'maxChainDepth' => 10,
            'maxRunsPerMinute' => 60,
            ...$overrides,
        ];
    }

    public function test_org_admin_sets_retention_to_forever(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), $this->settingsForm(['keepForever' => true, 'defaultRetentionDays' => '']))
            ->assertSessionHasNoErrors();

        $this->assertNull($this->organization()->default_retention_days);
        $this->assertDatabaseHas('audit_logs', ['action' => 'organization.settings_updated']);
    }

    public function test_the_page_is_the_general_tab_of_org_settings_without_registration(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->get(route('admin.settings'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/settings')
                ->where('title', 'General')
                ->where('orgSettings.tabs.6.label', 'General')
                ->where('orgSettings.tabs.6.current', true)
                ->missing('settings.allowRegistration'));
    }

    public function test_requires_a_retention_period_unless_kept_forever(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), $this->settingsForm(['keepForever' => false, 'defaultRetentionDays' => '']))
            ->assertSessionHasErrors(['defaultRetentionDays' => 'The default retention days field is required.']);

        $this->assertSame(30, $this->organization()->default_retention_days);
    }

    public function test_org_admin_sets_the_maximum_chain_depth(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->get(route('admin.settings'))
            ->assertInertia(fn (Assert $page) => $page->where('settings.maxChainDepth', 10));

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), $this->settingsForm(['maxChainDepth' => '0']))
            ->assertSessionHasErrors(['maxChainDepth' => 'The max chain depth field must be at least 1.']);

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), $this->settingsForm(['maxChainDepth' => '4']))
            ->assertSessionHasNoErrors();

        $this->assertSame(4, $this->organization()->max_chain_depth);
    }

    public function test_org_admin_sets_the_default_run_limit(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->get(route('admin.settings'))
            ->assertInertia(fn (Assert $page) => $page->where('settings.maxRunsPerMinute', 60));

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), $this->settingsForm(['maxRunsPerMinute' => '0']))
            ->assertSessionHasErrors(['maxRunsPerMinute' => 'The max runs per minute field must be at least 1.']);

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), $this->settingsForm(['maxRunsPerMinute' => '120']))
            ->assertSessionHasNoErrors();

        $this->assertSame(120, $this->organization()->max_runs_per_minute);
    }

    public function test_org_admin_turns_off_account_deletion(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->get(route('admin.settings'))
            ->assertInertia(fn (Assert $page) => $page->where('settings.allowAccountDeletion', true));

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), $this->settingsForm(['allowAccountDeletion' => false]))
            ->assertSessionHasNoErrors();

        $this->assertFalse($this->organization()->allow_account_deletion);
    }

    public function test_settings_live_in_the_json_column_and_fall_back_to_their_defaults(): void
    {
        $organization = Organization::factory()->create();

        $this->assertSame(10, $organization->max_chain_depth);
        $this->assertTrue($organization->allow_account_deletion);

        $organization->fill(['max_chain_depth' => 4]);

        $this->assertSame(['max_chain_depth'], $organization->changedFields());

        $organization->save();

        $this->assertSame(['max_chain_depth' => 4], $organization->fresh()->settings);
    }
}
