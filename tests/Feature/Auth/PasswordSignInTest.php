<?php

namespace Tests\Feature\Auth;

use App\Enums\OrgRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\OidcDomain;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PasswordSignInTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private OidcProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->organization();
        $this->provider = OidcProvider::factory()->for($this->organization)->create(['name' => 'Okta']);
    }

    private function signedInThroughTheProvider(User $user): User
    {
        OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $user->id, 'subject' => 'subject-'.$user->id]);

        return $user;
    }

    private function turnPasswordsOff(): void
    {
        $this->organization->update(['password_sign_in' => false]);
    }

    /**
     * Once passwords are off, a request counts as signed in only through an
     * enabled provider.
     */
    private function throughTheProvider(): static
    {
        return $this->withSession(['auth.signed_in_with' => ['method' => 'oidc', 'provider_id' => $this->provider->id]]);
    }

    /**
     * What the email and password settings send.
     *
     * @return array{passwordSignIn: bool, twoFactor: string}
     */
    private function signInMethods(bool $passwordSignIn, string $twoFactor = 'optional'): array
    {
        return ['passwordSignIn' => $passwordSignIn, 'twoFactor' => $twoFactor];
    }

    public function test_org_admins_turn_password_sign_in_off_once_a_provider_is_enabled(): void
    {
        $admin = $this->signedInThroughTheProvider(User::factory()->orgAdmin()->create());

        $this->actingAs($admin)->get(route('admin.sign-in-providers'))
            ->assertInertia(fn (Assert $page) => $page->component('admin/sign-in-providers')->where('passwordSignIn', true));

        $this->actingAs($admin)->put(route('admin.sign-in-providers.sign-in-methods'), $this->signInMethods(false))
            ->assertSessionHasNoErrors();

        $this->assertFalse($this->organization->refresh()->password_sign_in);
        $this->assertDatabaseHas('audit_logs', ['action' => 'organization.settings_updated']);
    }

    public function test_the_password_card_summarizes_what_is_saved_and_the_modal_starts_from_it(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->get(route('admin.sign-in-providers'))->assertInertia(fn (Assert $page) => $page
            ->where('twoFactor', 'optional')
            ->where('twoFactorLabel', 'Optional'));

        $this->actingAs($admin)->put(route('admin.sign-in-providers.sign-in-methods'), $this->signInMethods(true, 'required'))
            ->assertSessionHasNoErrors();

        $this->throughTheProvider()->actingAs($admin)->get(route('admin.sign-in-providers'))->assertInertia(fn (Assert $page) => $page
            ->where('twoFactor', 'required')
            ->where('twoFactorLabel', 'Required'));
    }

    public function test_password_sign_in_cant_be_turned_off_without_an_enabled_provider(): void
    {
        $this->provider->update(['enabled' => false]);
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->put(route('admin.sign-in-providers.sign-in-methods'), $this->signInMethods(false))
            ->assertSessionHasErrors('passwordSignIn');

        $this->assertTrue($this->organization->refresh()->password_sign_in);
    }

    public function test_password_sign_in_stays_on_until_the_admin_has_signed_in_with_an_enabled_provider(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->put(route('admin.sign-in-providers.sign-in-methods'), $this->signInMethods(false))
            ->assertSessionHasErrors(['passwordSignIn' => 'Sign in with one of the enabled sign-in providers yourself first, to check it works for you, then turn password sign-in off.']);

        $this->assertTrue($this->organization->refresh()->password_sign_in);

        $this->signedInThroughTheProvider($admin);
        $this->actingAs($admin)->put(route('admin.sign-in-providers.sign-in-methods'), $this->signInMethods(false))
            ->assertSessionHasNoErrors();

        $this->assertFalse($this->organization->refresh()->password_sign_in);
    }

    public function test_password_sign_in_stays_on_while_it_would_leave_someone_with_no_way_in(): void
    {
        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'acme.com']);
        $admin = $this->signedInThroughTheProvider(User::factory()->orgAdmin()->create(['name' => 'Ada', 'email' => 'ada@acme.com']));
        $consultant = User::factory()->orgMember()->create(['name' => 'Dana', 'email' => 'dana@consulting.example']);

        $this->actingAs($admin)->put(route('admin.sign-in-providers.sign-in-methods'), $this->signInMethods(false))
            ->assertSessionHasErrors(['passwordSignIn' => 'This would leave Dana with no way to sign in. Add or turn on a sign-in provider that accepts their email address, or deactivate them, first.']);

        $this->assertTrue($this->organization->refresh()->password_sign_in);

        $consultant->organizations()->updateExistingPivot($this->organization->id, ['deactivated_at' => now()]);
        $this->actingAs($admin)->put(route('admin.sign-in-providers.sign-in-methods'), $this->signInMethods(false))
            ->assertSessionHasNoErrors();

        $this->assertFalse($this->organization->refresh()->password_sign_in);
    }

    public function test_everyone_left_with_no_way_in_is_counted_and_the_first_named(): void
    {
        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'acme.com']);
        $admin = $this->signedInThroughTheProvider(User::factory()->orgAdmin()->create(['email' => 'ada@acme.com']));

        foreach (['Bo', 'Cy', 'Di', 'Ed', 'Flo'] as $name) {
            User::factory()->orgMember()->create(['name' => $name, 'email' => strtolower($name).'@elsewhere.example']);
        }

        $this->actingAs($admin)->put(route('admin.sign-in-providers.sign-in-methods'), $this->signInMethods(false))
            ->assertSessionHasErrors(['passwordSignIn' => 'This would leave 5 people with no way to sign in: Bo, Cy, Di, and 2 others. Add or turn on a sign-in provider that accepts their email addresses, or deactivate them, first.']);
    }

    public function test_saving_a_provider_leaves_the_password_switch_as_saved(): void
    {
        $this->turnPasswordsOff();
        $admin = User::factory()->orgAdmin()->create();

        $this->throughTheProvider()->actingAs($admin)->put(route('admin.sign-in-provider.update', $this->provider), [
            'name' => 'Okta SSO',
            'issuer' => $this->provider->issuer,
            'clientId' => $this->provider->client_id,
            'scopes' => $this->provider->scopes,
            'enabled' => true,
        ])->assertSessionHasNoErrors();

        $this->assertFalse($this->organization()->refresh()->password_sign_in);
        $this->throughTheProvider()->actingAs($admin)->get(route('admin.sign-in-providers'))
            ->assertInertia(fn (Assert $page) => $page->where('passwordSignIn', false));
    }

    public function test_the_last_enabled_provider_cant_be_turned_off_or_deleted_while_passwords_are_off(): void
    {
        $this->turnPasswordsOff();
        $admin = User::factory()->orgAdmin()->create();

        $this->throughTheProvider()->actingAs($admin)->patch(route('admin.sign-in-provider.enabled', $this->provider), ['enabled' => false])
            ->assertSessionHasErrors('enabled');
        $this->throughTheProvider()->actingAs($admin)->delete(route('admin.sign-in-provider.destroy', $this->provider));

        $this->assertTrue($this->provider->refresh()->enabled);
    }

    public function test_the_recovery_command_turns_password_sign_in_back_on(): void
    {
        $this->turnPasswordsOff();

        $this->artisan('sign-in:enable-password-login')->assertSuccessful();

        $this->assertTrue($this->organization->refresh()->password_sign_in);
    }

    public function test_the_sign_in_page_offers_no_password_when_the_organization_has_it_off(): void
    {
        OidcProvider::factory()->for($this->organization)->create(['name' => 'Entra ID']);
        User::factory()->orgMember()->create(['email' => 'ada@example.com']);
        $this->turnPasswordsOff();

        $this->withSession(['login.email' => 'ada@example.com'])->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('auth/login')
                ->where('providers', fn ($providers) => collect($providers)->pluck('slug')->contains('okta'))
                ->where('passwordAllowed', false));
    }

    public function test_the_sign_in_page_goes_straight_to_the_only_provider(): void
    {
        User::factory()->orgMember()->create(['email' => 'ada@example.com']);
        $this->turnPasswordsOff();

        $this->withSession(['login.email' => 'ada@example.com'])->get(route('login'))
            ->assertRedirect(route('oidc.redirect', $this->provider));

        $this->withSession(['login.email' => 'ada@example.com', 'status' => 'Something to say'])->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('providers.0.slug', 'okta')->where('status', 'Something to say'));
    }

    public function test_a_visit_from_the_sign_in_page_leaves_for_the_only_provider_in_full(): void
    {
        User::factory()->orgMember()->create(['email' => 'ada@example.com']);
        $this->turnPasswordsOff();

        $this->withSession(['login.email' => 'ada@example.com'])
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
            ->get(route('login'))
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('oidc.redirect', $this->provider));
    }

    public function test_an_unknown_email_still_gets_the_password(): void
    {
        $this->turnPasswordsOff();

        $this->withSession(['login.email' => 'nobody@elsewhere.example'])->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('passwordAllowed', true));
    }

    public function test_a_correct_password_is_refused_when_the_organization_has_passwords_off(): void
    {
        $user = User::factory()->orgMember()->create();
        $this->turnPasswordsOff();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => __('auth.login.your_organization_signs_in_with')]);

        $this->assertGuest();
    }

    public function test_a_password_works_while_any_of_the_persons_organizations_accepts_one(): void
    {
        $user = User::factory()->orgMember()->create();
        $user->organizations()->attach(Organization::factory()->create(), ['role' => OrgRole::Member->value]);
        $this->turnPasswordsOff();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($user);
    }

    public function test_someone_signed_in_with_a_password_is_sent_to_sign_in_again_once_passwords_are_off(): void
    {
        $user = User::factory()->orgMember()->create();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $this->turnPasswordsOff();

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('login.email', $user->email);

        $this->assertGuest();
    }

    public function test_someone_signed_in_through_the_organizations_provider_stays_signed_in(): void
    {
        $user = User::factory()->orgMember()->create();
        $this->turnPasswordsOff();

        $this->actingAs($user)
            ->withSession(['auth.signed_in_with' => ['method' => 'oidc', 'provider_id' => $this->provider->id]])
            ->get(route('dashboard'))
            ->assertOk();
    }

    public function test_security_settings_and_reset_links_go_away_while_passwords_are_off(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $member = User::factory()->orgMember()->create();
        $this->turnPasswordsOff();
        $session = ['auth.signed_in_with' => ['method' => 'oidc', 'provider_id' => $this->provider->id]];

        $this->actingAs($admin)->withSession($session)->get(route('security.edit'))->assertNotFound();
        $this->actingAs($admin)->withSession($session)->get(route('profile.edit'))->assertDontSee(route('security.edit'));

        $this->actingAs($admin)->withSession($session)->get(route('admin.users'))->assertInertia(fn (Assert $page) => $page
            ->where('users', fn ($users) => collect($users)->every(fn (array $user) => $user['canGenerateResetLink'] === false)));
        $this->actingAs($admin)->withSession($session)->post(route('admin.users.reset-link', $member->id))->assertNotFound();
    }
}
