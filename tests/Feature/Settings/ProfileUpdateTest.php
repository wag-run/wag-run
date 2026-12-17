<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $this->actingAs($user = User::factory()->create());

        $this->get(route('profile.edit'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('settings/profile')
            ->where('name', $user->name)
            ->where('email', $user->email));
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $this->patch(route('profile.update'), ['name' => 'Test User', 'email' => 'test@example.com'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.variant', 'success');

        $user->refresh();

        $this->assertEquals('Test User', $user->name);
        $this->assertEquals('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_is_stored_in_lowercase_so_the_user_can_still_log_in(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $this->patch(route('profile.update'), ['name' => 'Test User', 'email' => 'Test@Example.com'])->assertSessionHasNoErrors();

        $this->assertEquals('test@example.com', $user->refresh()->email);

        $this->post(route('logout'));

        $this->post(route('login.store'), [
            'email' => 'Test@Example.com',
            'password' => 'password',
        ]);

        $this->assertAuthenticatedAs($user);
    }

    public function test_email_must_be_unique_regardless_of_case(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->actingAs(User::factory()->create());

        $this->patch(route('profile.update'), ['name' => 'Test User', 'email' => 'Taken@Example.com'])->assertSessionHasErrors('email');
    }

    public function test_email_verification_status_is_unchanged_when_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $this->patch(route('profile.update'), ['name' => 'Test User', 'email' => $user->email])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.variant', 'success');

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_user_can_delete_their_account(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $this->delete(route('profile.destroy'))
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertNull($user->fresh());
        $this->assertFalse(auth()->check());
    }

    public function test_delete_account_is_offered_only_when_the_organization_disables_deletion(): void
    {
        $this->actingAs(User::factory()->orgMember()->create());

        $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page->where('canDeleteAccount', true));

        $this->organization()->update(['allow_account_deletion' => false]);

        $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page->where('canDeleteAccount', false));
    }

    public function test_account_deletion_is_refused_when_the_organization_disables_it(): void
    {
        $user = User::factory()->orgMember()->create();
        $this->organization()->update(['allow_account_deletion' => false]);

        $this->actingAs($user);

        $this->delete(route('profile.destroy'))->assertForbidden();

        $this->assertNotNull($user->fresh());
    }
}
