<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Inertia\Support\SessionKey;
use Tests\TestCase;

class ManageUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_org_admin_promotes_and_demotes_another_user(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $member = User::factory()->orgMember()->create();

        $this->actingAs($admin)->post(route('admin.users.promote', $member->id))->assertSessionHasNoErrors();
        $this->assertTrue($member->isOrgAdmin());

        $this->actingAs($admin)->post(route('admin.users.demote', $member->id))->assertSessionHasNoErrors();
        $this->assertFalse($member->isOrgAdmin());

        $this->assertDatabaseHas('audit_logs', ['action' => 'user.promoted', 'subject_id' => $member->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.demoted', 'subject_id' => $member->id]);
    }

    public function test_last_org_admin_cannot_be_demoted(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)
            ->post(route('admin.users.demote', $admin->id))
            ->assertSessionHasErrors(['user' => 'The last organization admin cannot be demoted.']);

        $this->assertTrue($admin->isOrgAdmin());
    }

    public function test_last_active_org_admin_cannot_be_deactivated(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $other = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->post(route('admin.users.deactivate', $other->id))->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.users.deactivate', $admin->id))->assertSessionHasErrors(['user']);

        $this->assertFalse($other->isOrgAdmin());

        $this->actingAs($admin)
            ->post(route('admin.users.demote', $admin->id))
            ->assertSessionHasErrors(['user' => 'The last organization admin cannot be demoted.']);
    }

    public function test_admin_cannot_deactivate_themselves(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        User::factory()->orgAdmin()->create();

        $this->actingAs($admin)
            ->post(route('admin.users.deactivate', $admin->id))
            ->assertSessionHasErrors(['user' => 'You cannot deactivate your own account.']);

        $this->assertFalse($admin->isDeactivated());
    }

    public function test_deactivation_ends_sessions_and_reactivation_restores_access(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $member = User::factory()->orgMember()->create();
        DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $member->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($admin)->post(route('admin.users.deactivate', $member->id))->assertSessionHasNoErrors();
        $this->assertTrue($member->isDeactivated());
        $this->assertDatabaseMissing('sessions', ['user_id' => $member->id]);

        $this->actingAs($admin)->post(route('admin.users.reactivate', $member->id))->assertSessionHasNoErrors();
        $this->assertFalse($member->isDeactivated());
    }

    public function test_generated_password_reset_link_carries_a_valid_token(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $member = User::factory()->orgMember()->create();

        $this->actingAs($admin)->post(route('admin.users.reset-link', $member->id))
            ->assertInertiaFlash('resetLink.email', $member->email);

        $link = session(SessionKey::FLASH_DATA)['resetLink']['link'];
        $token = basename(parse_url($link, PHP_URL_PATH));

        $this->assertTrue(Password::broker()->tokenExists($member, $token));
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.password_reset_link_generated', 'subject_id' => $member->id]);
    }

    public function test_last_org_admin_cannot_delete_their_account(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)
            ->delete(route('profile.destroy'))
            ->assertSessionHasErrors(['user' => __('settings.delete_user_modal.you_are_the_last_organization')]);

        $this->assertModelExists($admin);
    }
}
