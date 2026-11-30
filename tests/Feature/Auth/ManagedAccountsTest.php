<?php

namespace Tests\Feature\Auth;

use App\Enums\OrgRole;
use App\Models\OidcDomain;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Invitations;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Accounts an organization manages, which share an email with the person's
 * own account but sign in only through the organization's provider.
 */
class ManagedAccountsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $agency;

    private Organization $acme;

    private User $shared;

    private User $managed;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.self_hosted' => false]);
        $this->agency = Organization::factory()->create(['name' => 'Agency']);
        $this->acme = Organization::factory()->create(['name' => 'Acme']);
        $this->shared = User::factory()->create(['email' => 'jo@agency.example']);
        $this->shared->organizations()->attach($this->agency, ['role' => OrgRole::Admin->value]);
        $this->managed = User::factory()->managedBy($this->acme)->create(['email' => 'jo@agency.example', 'password' => 'managed-password']);
    }

    public function test_an_email_has_one_shared_account_and_one_managed_account_per_organization(): void
    {
        $this->expectException(QueryException::class);

        User::factory()->managedBy($this->acme)->create(['email' => 'jo@agency.example']);
    }

    public function test_a_second_shared_account_at_the_email_is_refused(): void
    {
        $this->expectException(QueryException::class);

        User::factory()->create(['email' => 'jo@agency.example']);
    }

    public function test_a_managed_account_never_signs_in_with_a_password(): void
    {
        $this->withSession(['login.email' => 'jo@agency.example', 'login.organization' => $this->acme->id])
            ->post(route('login.store'), ['email' => 'jo@agency.example', 'password' => 'managed-password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post(route('login.store'), ['email' => 'jo@agency.example', 'password' => 'password']);
        $this->assertAuthenticatedAs($this->shared);
    }

    public function test_password_resets_only_find_the_shared_account(): void
    {
        $this->assertTrue(Password::broker()->getUser(['email' => 'jo@agency.example'])->is($this->shared));

        $this->managed->update(['email' => 'only-managed@agency.example']);

        $this->assertNull(Password::broker()->getUser(['email' => 'only-managed@agency.example']));
    }

    public function test_the_sign_in_page_offers_the_managing_organization_only_through_its_providers(): void
    {
        $this->acme->update(['password_sign_in' => true]);
        OidcProvider::factory()->for($this->acme)->create(['name' => 'Acme Entra']);
        $this->withSession(['login.email' => 'jo@agency.example']);

        $this->get(route('login'))->assertSee('Agency')->assertSee('Acme');

        $this->withSession(['login.email' => 'jo@agency.example', 'login.organization' => $this->acme->id])
            ->get(route('login'))
            ->assertRedirect(route('oidc.redirect', $this->acme->oidcProviders()->sole()));
    }

    public function test_a_managed_account_cannot_accept_an_invitation_to_another_organization(): void
    {
        Notification::fake();
        $other = Workspace::factory()->for(Organization::factory())->create();
        [, $token] = app(Invitations::class)->invite($other->organization, 'jo@agency.example', User::factory()->create());

        Livewire::actingAs($this->managed)->test('pages::invitations.show', ['token' => $token])
            ->call('accept')
            ->assertHasErrors('invitation');

        $this->assertFalse($this->managed->organizations()->whereKey($other->organization_id)->exists());
    }

    public function test_a_managed_account_has_no_security_page_and_cannot_delete_itself(): void
    {
        $this->actingAs($this->managed)->get(route('security.edit'))->assertNotFound();
        $this->actingAs($this->managed)->get(route('profile.edit'))->assertDontSee(route('security.edit'));

        Livewire::actingAs($this->managed)->test('pages::settings.delete-user-modal')
            ->call('deleteUser')
            ->assertForbidden();
    }

    public function test_a_managed_account_s_email_is_unique_only_among_its_organizations_managed_accounts(): void
    {
        User::factory()->managedBy($this->acme)->create(['email' => 'taken@acme.example']);

        Livewire::actingAs($this->managed)->test('pages::settings.profile')
            ->set('email', 'taken@acme.example')
            ->call('updateProfileInformation')
            ->assertHasErrors('email');

        User::factory()->create(['email' => 'shared-only@agency.example']);

        Livewire::actingAs($this->managed)->test('pages::settings.profile')
            ->set('email', 'shared-only@agency.example')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();
    }

    public function test_on_the_hosted_version_admins_reset_credentials_only_for_accounts_their_organization_controls(): void
    {
        $this->acme->update(['password_sign_in' => true]);
        $admin = User::factory()->create();
        $admin->organizations()->attach($this->acme, ['role' => OrgRole::Admin->value]);
        $admin->forceFill(['current_organization_id' => $this->acme->id])->save();
        $outsider = User::factory()->withTwoFactor()->create(['email' => 'sam@elsewhere.example']);
        $outsider->organizations()->attach($this->acme, ['role' => OrgRole::Member->value]);

        Livewire::actingAs($admin)->test('pages::admin.users')->call('generateResetLink', $outsider->id)->assertForbidden();
        Livewire::actingAs($admin)->test('pages::admin.users')->call('resetTwoFactor', $outsider->id)->assertForbidden();
        Livewire::actingAs($admin)->test('pages::admin.users')->call('generateResetLink', $this->managed->id)->assertForbidden();

        $provider = OidcProvider::factory()->for($this->acme)->create();
        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'elsewhere.example', 'verified_at' => now()]);

        Livewire::actingAs($admin)->test('pages::admin.users')->call('generateResetLink', $outsider->id)->assertSet('resetLinkFor', 'sam@elsewhere.example');
    }

    public function test_admins_delete_a_managed_account_once_it_is_deactivated(): void
    {
        $admin = User::factory()->create();
        $admin->organizations()->attach($this->acme, ['role' => OrgRole::Admin->value]);
        $admin->forceFill(['current_organization_id' => $this->acme->id])->save();

        Livewire::actingAs($admin)->test('pages::admin.users')->call('deleteAccount', $this->managed->id)->assertHasErrors('user');
        $this->assertModelExists($this->managed);

        Livewire::actingAs($admin)->test('pages::admin.users')
            ->call('deactivate', $this->managed->id)
            ->call('deleteAccount', $this->managed->id)
            ->assertHasNoErrors();

        $this->assertModelMissing($this->managed);
        $this->assertModelExists($this->shared);
    }

    public function test_the_switcher_offers_to_sign_in_to_the_other_account_s_organizations(): void
    {
        $this->actingAs($this->shared)->get(route('profile.edit'))
            ->assertSee('data-test="switcher-other-account-'.$this->acme->id.'"', false)
            ->assertSee('Sign in to Acme')
            ->assertSee('You will be logged out of Agency.')
            ->assertDontSee('data-test="managed-badge"', false);

        $this->actingAs($this->managed)->get(route('profile.edit'))
            ->assertSee('data-test="switcher-other-account-'.$this->agency->id.'"', false)
            ->assertSee('Sign in to Agency')
            ->assertSee('You will be logged out of Acme.');
    }

    public function test_the_switcher_leaves_out_other_accounts_until_the_email_is_confirmed(): void
    {
        $this->shared->forceFill(['email_verified_at' => null])->save();

        $this->assertTrue($this->shared->otherAccountOrganizations()->isEmpty());
    }

    public function test_signing_in_to_another_account_s_organization_signs_out_and_starts_its_sign_in(): void
    {
        $provider = OidcProvider::factory()->for($this->acme)->create(['name' => 'Acme Entra']);
        $this->acme->update(['password_sign_in' => false]);

        $this->actingAs($this->shared)
            ->post(route('organizations.sign-in', $this->acme))
            ->assertRedirect(route('login'))
            ->assertSessionHas('login.email', 'jo@agency.example')
            ->assertSessionHas('login.organization', $this->acme->id);

        $this->assertGuest();
        $this->get(route('login'))->assertRedirect(route('oidc.redirect', $provider));
    }

    public function test_only_the_other_account_s_organizations_can_be_signed_in_to_from_the_switcher(): void
    {
        $this->actingAs($this->shared)->post(route('organizations.sign-in', $this->agency))->assertNotFound();
        $this->actingAs($this->shared)->post(route('organizations.sign-in', Organization::factory()->create()))->assertNotFound();

        $this->assertAuthenticatedAs($this->shared);
    }

    public function test_the_profile_says_who_manages_a_managed_account(): void
    {
        $note = 'This account is managed by Acme. The administrators for this organization can manage these details, deactivate, or delete your account.';

        $this->actingAs($this->managed)->get(route('profile.edit'))->assertSee($note);
        $this->actingAs($this->shared)->get(route('profile.edit'))->assertDontSee('data-test="managed-account-note"', false);
    }

    public function test_a_managed_account_shows_a_badge_by_its_name_and_says_its_tokens_only_work_for_its_organization(): void
    {
        $this->actingAs($this->managed)->get(route('api-tokens.edit'))
            ->assertSee('data-test="managed-badge"', false)
            ->assertSee('This is a managed account, so its tokens only work for Acme.');

        $this->actingAs($this->shared)->get(route('api-tokens.edit'))
            ->assertDontSee('data-test="managed-badge"', false)
            ->assertDontSee('data-test="managed-tokens-note"', false);
    }
}
