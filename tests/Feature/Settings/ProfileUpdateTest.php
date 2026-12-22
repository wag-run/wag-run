<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Notifications\ConfirmEmailChangeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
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

    public function test_the_name_is_saved_and_a_new_email_waits_for_the_link_sent_to_it(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'old@example.com']);

        $this->actingAs($user);

        $this->patch(route('profile.update'), ['name' => 'Test User', 'email' => 'new@example.com'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.variant', 'success');

        $user->refresh();

        $this->assertEquals('Test User', $user->name);
        $this->assertEquals('old@example.com', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertEquals('new@example.com', $user->pending_email);
        Notification::assertSentOnDemand(ConfirmEmailChangeNotification::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'new@example.com');

        $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page->where('email', 'old@example.com')->where('pendingEmail', 'new@example.com'));
    }

    public function test_opening_the_link_changes_the_email_and_counts_it_as_verified(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create(['email' => 'old@example.com']);

        $this->actingAs($user)->patch(route('profile.update'), ['name' => $user->name, 'email' => 'Test@Example.com']);

        Notification::assertSentOnDemand(ConfirmEmailChangeNotification::class, function (ConfirmEmailChangeNotification $notification) {
            $this->get($notification->url())->assertRedirect(route('profile.edit'));

            return true;
        });

        $user->refresh();
        $this->assertEquals('test@example.com', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->pending_email);

        $this->post(route('logout'));
        $this->post(route('login.store'), ['email' => 'Test@Example.com', 'password' => 'password']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_link_does_nothing_once_changed_cancelled_tampered_with_or_opened_by_someone_else(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'old@example.com']);
        $this->actingAs($user);

        $this->patch(route('profile.update'), ['name' => $user->name, 'email' => 'first@example.com']);
        $first = (new ConfirmEmailChangeNotification($user->refresh()))->url();
        $this->patch(route('profile.update'), ['name' => $user->name, 'email' => 'second@example.com']);
        $second = (new ConfirmEmailChangeNotification($user->refresh()))->url();

        $this->get($first)->assertForbidden();
        $this->get(str_replace(sha1('second@example.com'), sha1('first@example.com'), $second))->assertForbidden();
        $this->actingAs(User::factory()->create())->get($second)->assertForbidden();

        $this->actingAs($user)->delete(route('profile.email.cancel'));
        $this->get($second)->assertForbidden();

        $this->assertEquals('old@example.com', $user->refresh()->email);
        $this->assertNull($user->pending_email);
    }

    public function test_the_link_refuses_an_address_another_account_took_in_the_meantime(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'old@example.com']);

        $this->actingAs($user)->patch(route('profile.update'), ['name' => $user->name, 'email' => 'new@example.com']);
        $url = (new ConfirmEmailChangeNotification($user->refresh()))->url();
        User::factory()->create(['email' => 'new@example.com']);

        $this->get($url)->assertRedirect(route('profile.edit'))->assertInertiaFlash('toast.variant', 'danger');

        $this->assertEquals('old@example.com', $user->refresh()->email);
        $this->assertNull($user->pending_email);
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
