<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\DelegatedAccess;
use App\Models\OidcDomain;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SignInProvidersTest extends TestCase
{
    use RefreshDatabase;

    public function test_org_admins_add_a_provider_with_an_encrypted_secret(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        Livewire::actingAs($admin)->test('pages::admin.sign-in-providers')
            ->call('create')
            ->set('name', 'Acme ID')
            ->set('issuer', 'https://id.example.com/')
            ->set('clientId', 'wag-run')
            ->set('clientSecret', 'shh-secret')
            ->call('save')
            ->assertHasNoErrors();

        $provider = OidcProvider::sole();
        $this->assertSame('https://id.example.com', $provider->issuer);
        $this->assertSame('shh-secret', $provider->client_secret);
        $this->assertDatabaseMissing('oidc_providers', ['client_secret' => 'shh-secret']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'oidc_provider.created', 'subject_id' => $provider->id]);
    }

    public function test_the_redirect_uri_shown_before_saving_is_the_one_saved(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        OidcProvider::factory()->for(Organization::factory())->create(['name' => 'Okta']);

        $component = Livewire::actingAs($admin)->test('pages::admin.sign-in-providers')
            ->call('create')
            ->set('name', 'Okta');

        $shown = $component->instance()->callbackUrl();
        $this->assertMatchesRegularExpression('#/auth/oidc/[0-9a-f-]{36}/callback$#', $shown);

        $component->set('issuer', 'https://acme.okta.com')
            ->set('clientId', 'wag-run')
            ->set('clientSecret', 'shh')
            ->call('save')
            ->assertHasNoErrors();

        $saved = $this->organization()->oidcProviders()->sole();
        $this->assertSame($shown, route('oidc.callback', $saved));
        $this->assertStringEndsWith('/auth/oidc/'.$saved->id.'/callback', $shown);
    }

    public function test_two_providers_in_one_organization_cant_share_a_name(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        OidcProvider::factory()->for($this->organization())->create(['name' => 'Okta']);
        $other = OidcProvider::factory()->for($this->organization())->create(['name' => 'Entra ID']);

        Livewire::actingAs($admin)->test('pages::admin.sign-in-providers')
            ->call('create')
            ->set('name', 'Okta')
            ->set('issuer', 'https://acme.okta.com')
            ->set('clientId', 'wag-run')
            ->set('clientSecret', 'shh')
            ->call('save')
            ->assertHasErrors(['name' => 'Another provider already uses this name.']);

        Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $other])
            ->set('name', 'Okta')
            ->call('save')
            ->assertHasErrors('name');

        $this->assertSame(2, OidcProvider::count());
        $this->assertSame('Entra ID', $other->refresh()->name);
    }

    public function test_changing_the_issuer_clears_the_providers_links_but_not_the_accounts(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create(['issuer' => 'https://old.example.com']);
        $other = OidcProvider::factory()->for($this->organization())->create();
        $user = User::factory()->orgMember()->create();
        OidcIdentity::create(['oidc_provider_id' => $provider->id, 'user_id' => $user->id, 'subject' => '1001']);
        $otherLink = OidcIdentity::create(['oidc_provider_id' => $other->id, 'user_id' => $user->id, 'subject' => '1001']);

        $component = Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->set('name', 'Renamed')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(1, $provider->identities()->count());

        $component
            ->set('issuer', 'https://new.example.com/')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(0, $provider->identities()->count());
        $this->assertModelExists($otherLink);
        $this->assertModelExists($user);
        $this->assertTrue($user->isActiveIn($this->organization()));
        $this->assertContains(['changed' => ['issuer'], 'links_cleared' => 1], AuditLog::query()->where('action', 'oidc_provider.updated')->pluck('metadata')->all());
    }

    public function test_the_issuer_must_be_https(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        Livewire::actingAs($admin)->test('pages::admin.sign-in-providers')
            ->set('name', 'Plain')
            ->set('issuer', 'http://id.example.com')
            ->set('clientId', 'wag-run')
            ->set('clientSecret', 'shh')
            ->call('save')
            ->assertHasErrors('issuer');

        $this->assertSame(0, OidcProvider::count());
    }

    public function test_plain_http_on_localhost_is_accepted_only_on_a_self_hosted_install(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $form = fn () => Livewire::actingAs($admin)->test('pages::admin.sign-in-providers')
            ->set('name', 'Local')
            ->set('issuer', 'http://localhost:9000')
            ->set('clientId', 'wag-run')
            ->set('clientSecret', 'shh')
            ->call('save');

        config(['app.self_hosted' => false]);
        $form()->assertHasErrors('issuer');
        $this->assertSame(0, OidcProvider::count());

        config(['app.self_hosted' => true]);
        $form()->assertHasNoErrors();
        $this->assertSame(1, OidcProvider::count());
    }

    public function test_editing_keeps_the_secret_and_the_redirect_uri_when_left_alone(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create(['name' => 'Acme ID', 'client_secret' => 'original']);

        Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->assertSet('clientSecret', '')
            ->set('name', 'Acme Identity')
            ->call('save')
            ->assertHasNoErrors();

        $redirectUri = route('oidc.callback', $provider);
        $provider->refresh();
        $this->assertSame('Acme Identity', $provider->name);
        $this->assertSame($redirectUri, route('oidc.callback', $provider));
        $this->assertSame('original', $provider->client_secret);
    }

    public function test_each_provider_card_shows_its_delegated_access_and_how_many_members_are_ready(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create(['name' => 'Acme ID']);
        OidcProvider::factory()->for($this->organization())->create(['name' => 'Other ID']);
        DelegatedAccess::factory()->for($provider, 'provider')->count(2)->create();
        OidcIdentity::create(['oidc_provider_id' => $provider->id, 'user_id' => User::factory()->orgMember()->create()->id, 'subject' => 'a', 'refresh_token' => 'kept']);
        OidcIdentity::create(['oidc_provider_id' => $provider->id, 'user_id' => User::factory()->orgMember()->create()->id, 'subject' => 'b']);

        Livewire::actingAs($admin)->test('pages::admin.sign-in-providers')
            ->assertSeeInOrder(['Acme ID', '2 services', '1 of 2 ready', 'Other ID', 'None']);
    }

    public function test_a_providers_switch_asks_first_then_turns_it_off_and_the_old_delegated_access_address_opens_its_section(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create(['name' => 'Acme ID']);

        Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->assertSee('Turn off Acme ID?')
            ->set('enabled', false)
            ->assertHasNoErrors()
            ->assertSee('Turn on Acme ID?');

        $this->assertFalse($provider->refresh()->enabled);
        $this->assertSame(['enabled'], AuditLog::query()->where('action', 'oidc_provider.updated')->sole()->metadata['changed']);

        $this->actingAs($admin)->get('/admin/sign-in-providers/'.$provider->id.'/delegated-access')
            ->assertRedirect('/admin/sign-in-providers/'.$provider->id.'#delegated-access');
    }

    public function test_removing_a_verified_domain_asks_first_and_a_pending_one_does_not(): void
    {
        config(['app.self_hosted' => false]);
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create(['name' => 'Acme ID']);
        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'pending.example', 'verified_at' => null]);

        Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->assertDontSee('Remove verified domain');

        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com', 'verified_at' => now()]);

        Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->assertSee('Remove verified domain')
            ->assertSee('Remove acme.com from Acme ID?')
            ->assertSee('Adding it back means verifying it again with a DNS record.');
    }

    public function test_members_cannot_manage_providers(): void
    {
        $member = User::factory()->orgMember()->create();

        $this->actingAs($member)->get(route('admin.sign-in-providers'))->assertForbidden();
    }

    public function test_org_admins_add_an_email_domain_from_the_providers_page(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create(['name' => 'Acme ID']);

        Livewire::actingAs($admin)->test('pages::admin.sign-in-providers')
            ->assertSeeHtml('data-test="manage-acme-id"');

        Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->assertSee('No domains yet, so Acme ID accepts any email address.')
            ->set('addingDomain', true)
            ->set('newDomain', ' @Acme.COM ')
            ->call('addDomain')
            ->assertHasNoErrors()
            ->assertSet('addingDomain', false)
            ->assertSee('acme.com');

        $this->assertSame(['acme.com'], $provider->domains()->pluck('domain')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'oidc_provider.domain_added', 'subject_label' => 'acme.com']);
    }

    public function test_a_domain_belongs_to_one_provider_and_must_look_like_a_domain(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $okta = OidcProvider::factory()->for($this->organization())->create(['name' => 'Okta']);
        $entra = OidcProvider::factory()->for($this->organization())->create();
        OidcDomain::factory()->for($okta, 'provider')->create(['domain' => 'acme.com']);

        $component = Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $entra])
            ->set('newDomain', 'ACME.com')
            ->call('addDomain')
            ->assertHasErrors(['newDomain' => 'acme.com already belongs to Okta.']);

        $component->set('newDomain', 'not a domain')->call('addDomain')->assertHasErrors(['newDomain' => 'regex']);

        $this->assertSame(1, OidcDomain::count());
    }

    public function test_the_providers_table_shows_the_first_domain_and_how_many_more(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();
        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'beta.example']);
        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'alpha.example']);

        Livewire::actingAs($admin)->test('pages::admin.sign-in-providers')
            ->assertSeeInOrder(['alpha.example', '+1'])
            ->assertDontSee('beta.example');
    }

    public function test_org_admins_remove_a_domain(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();
        $domain = OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com']);

        Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->call('deleteDomain', $domain->id);

        $this->assertModelMissing($domain);
        $this->assertDatabaseHas('audit_logs', ['action' => 'oidc_provider.domain_deleted', 'subject_label' => 'acme.com']);
    }

    public function test_deleting_a_provider_deletes_its_domains(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();
        $domain = OidcDomain::factory()->for($provider, 'provider')->create();

        Livewire::actingAs($admin)->test('pages::admin.sign-in-providers')->call('delete', $provider->id);

        $this->assertModelMissing($domain);
    }

    public function test_members_cannot_add_email_domains(): void
    {
        $member = User::factory()->orgMember()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();

        Livewire::actingAs($member)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->assertForbidden();

        $this->assertSame(0, OidcDomain::count());
    }

    public function test_creating_accounts_for_new_people_needs_an_email_domain(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();

        $component = Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->set('allowRegistration', true)
            ->call('save')
            ->assertHasErrors('allowRegistration');

        $this->assertFalse($provider->refresh()->allow_registration);

        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com']);

        $component->set('allowRegistration', true)->call('save')->assertHasNoErrors();

        $this->assertTrue($provider->refresh()->allow_registration);
    }

    public function test_a_new_provider_cant_create_accounts_until_it_has_a_domain(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        Livewire::actingAs($admin)->test('pages::admin.sign-in-providers')
            ->call('create')
            ->set('name', 'Acme ID')
            ->set('issuer', 'https://id.example.com')
            ->set('clientId', 'wag-run')
            ->set('clientSecret', 'shh-secret')
            ->set('allowRegistration', true)
            ->call('save')
            ->assertHasErrors('allowRegistration');

        $this->assertSame(0, OidcProvider::count());
    }

    public function test_the_create_accounts_switch_is_off_limits_until_the_provider_has_a_domain(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();

        Livewire::actingAs($admin)->test('pages::admin.sign-in-providers')
            ->call('create')
            ->assertSet('canCreateAccounts', false)
            ->assertSee('Add the provider, then add an email domain in its Email domains section to turn this on.');

        $component = Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->assertSet('canCreateAccounts', false)
            ->assertSee('Add an email domain in the provider\'s Email domains section to turn this on.');

        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com']);

        $component->call('$refresh')
            ->assertSet('canCreateAccounts', true)
            ->assertDontSeeHtml('data-test="allow-registration-hint"');
    }

    public function test_on_the_hosted_version_creating_accounts_needs_a_verified_domain(): void
    {
        config(['app.self_hosted' => false]);
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();
        $domain = OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com', 'verified_at' => null]);

        $component = Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->assertSee('Add and verify an email domain in the provider\'s Email domains section to turn this on.')
            ->set('allowRegistration', true)
            ->call('save')
            ->assertHasErrors('allowRegistration');

        $this->assertFalse($provider->refresh()->allow_registration);

        $domain->update(['verified_at' => now()]);

        $component->set('allowRegistration', true)->call('save')->assertHasNoErrors();

        $this->assertTrue($provider->refresh()->allow_registration);
    }

    public function test_a_provider_that_creates_accounts_can_still_be_saved_after_its_domain_loses_verification(): void
    {
        config(['app.self_hosted' => false]);
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->allowingRegistration()->create();
        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com', 'verified_at' => null]);

        Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->set('name', 'Renamed')
            ->call('save')
            ->assertHasNoErrors()
            ->set('allowRegistration', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse($provider->refresh()->allow_registration);
    }

    public function test_the_only_provider_a_managed_account_can_use_cant_be_turned_off_or_deleted(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create(['name' => 'Acme ID']);
        User::factory()->managedBy($this->organization())->create(['name' => 'Cy', 'email' => 'cy@contractor.example']);
        $refusal = 'This would leave Cy with no way to sign in. Add or turn on a sign-in provider that accepts their email address, or deactivate them, first.';

        $component = Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->set('enabled', false)
            ->assertHasErrors(['enabled' => $refusal])
            ->call('delete', $provider->id);

        $this->assertTrue($provider->refresh()->enabled);

        OidcProvider::factory()->for($this->organization())->create(['name' => 'Replacement']);

        $component->call('delete', $provider->id);

        $this->assertModelMissing($provider);
    }

    public function test_a_provider_nobody_depends_on_can_be_turned_off_and_deleted(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();

        Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->set('enabled', false)
            ->assertHasNoErrors()
            ->call('delete', $provider->id);

        $this->assertModelMissing($provider);
    }

    public function test_a_domain_that_would_leave_someone_with_no_way_in_isnt_added(): void
    {
        $this->organization()->update(['password_sign_in' => false]);
        $admin = User::factory()->orgAdmin()->create(['name' => 'Ada', 'email' => 'ada@acme.com']);
        User::factory()->orgMember()->create(['name' => 'Dana', 'email' => 'dana@consulting.example']);
        $provider = OidcProvider::factory()->for($this->organization())->create();

        $component = Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->set('newDomain', 'acme.com')
            ->call('addDomain')
            ->assertHasErrors(['newDomain' => 'This would leave Dana with no way to sign in. Add or turn on a sign-in provider that accepts their email address, or deactivate them, first.']);

        $this->assertSame(0, OidcDomain::count());

        $component->set('newDomain', 'consulting.example')->call('addDomain')->assertHasErrors('newDomain');
        $this->assertSame(0, OidcDomain::count());

        OidcProvider::factory()->for($this->organization())->create(['name' => 'Consultants']);

        $component->set('newDomain', 'acme.com')->call('addDomain')->assertHasNoErrors();
        $this->assertSame(['acme.com'], $provider->domains()->pluck('domain')->all());
    }

    public function test_only_people_a_new_domain_would_leave_out_stop_it(): void
    {
        $this->organization()->update(['password_sign_in' => false]);
        $admin = User::factory()->orgAdmin()->create(['email' => 'ada@acme.com']);
        User::factory()->orgMember()->create(['email' => 'dana@consulting.example']);
        $provider = OidcProvider::factory()->for($this->organization())->create();
        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com']);

        Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->set('newDomain', 'acme.io')
            ->call('addDomain')
            ->assertHasNoErrors();

        $this->assertSame(['acme.com', 'acme.io'], $provider->domains()->orderBy('domain')->pluck('domain')->all());
    }

    public function test_removing_a_providers_last_domain_stops_it_creating_accounts(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->allowingRegistration()->create();
        $first = OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com']);
        $last = OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.io']);

        $component = Livewire::actingAs($admin)->test('pages::admin.sign-in-provider', ['provider' => $provider])
            ->call('deleteDomain', $first->id);

        $this->assertTrue($provider->refresh()->allow_registration);

        $component->call('deleteDomain', $last->id);

        $this->assertFalse($provider->refresh()->allow_registration);
    }
}
