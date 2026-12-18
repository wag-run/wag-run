<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrgSettingsNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_org_admins_reach_org_settings_from_the_user_menu_instead_of_the_sidebar(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user.isOrgAdmin', true)
                ->where('appUrls.orgSettings', route('admin.workspaces'))
                ->where('sidebar.pages', fn ($pages) => collect($pages)->doesntContain(fn (array $item): bool => $item['url'] === route('admin.users'))));
    }

    public function test_a_package_can_add_an_item_to_the_user_menu_for_some_people(): void
    {
        HandleInertiaRequests::addUserMenuItem('test-item', fn (User $user): ?array => $user->isOrgAdmin()
            ? ['label' => 'Test item', 'url' => route('home'), 'icon' => 'star']
            : null);

        $admin = User::factory()->orgAdmin()->create();
        $member = User::factory()->orgMember()->create();

        $this->actingAs($admin)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('userMenuItems', fn ($items) => collect($items)->firstWhere('key', 'test-item') === ['key' => 'test-item', 'label' => 'Test item', 'url' => route('home'), 'icon' => 'star']));
        $this->actingAs($member)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('userMenuItems', fn ($items) => collect($items)->doesntContain('key', 'test-item')));
    }

    public function test_members_do_not_see_org_settings_in_the_user_menu(): void
    {
        $member = User::factory()->orgMember()->create();

        $this->actingAs($member)->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('auth.user.isOrgAdmin', false));
    }

    #[DataProvider('orgSettingsRoutes')]
    public function test_every_org_settings_page_shows_the_tabs_and_the_audit_log_link(string $routeName): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->get(route($routeName))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('orgSettings.tabs', 7)
            ->where('orgSettings.tabs.0.url', route('admin.workspaces'))
            ->where('orgSettings.tabs.1.url', route('admin.users'))
            ->where('orgSettings.tabs.2.url', route('admin.sign-in-providers'))
            ->where('orgSettings.tabs.3.url', route('admin.email'))
            ->where('orgSettings.tabs.5.url', route('admin.masking'))
            ->where('orgSettings.tabs.6.url', route('admin.settings'))
            ->where('orgSettings.auditUrl', route('admin.audit')));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function orgSettingsRoutes(): array
    {
        return [
            'workspaces' => ['admin.workspaces'],
            'users' => ['admin.users'],
            'sign-in' => ['admin.sign-in-providers'],
            'email' => ['admin.email'],
            'masking' => ['admin.masking'],
            'general' => ['admin.settings'],
        ];
    }
}
