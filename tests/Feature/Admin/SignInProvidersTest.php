<?php

namespace Tests\Feature\Admin;

use App\Listeners\RememberSignInMethod;
use App\Models\AuditLog;
use App\Models\DelegatedAccess;
use App\Models\OidcDomain;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SignInProvidersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A request signed in through this provider, as with password sign-in
     * off the session counts only if its provider is one of the enabled ones.
     */
    private function signedInThrough(OidcProvider $provider): static
    {
        return $this->withSession([RememberSignInMethod::SESSION_KEY => ['method' => 'oidc', 'provider_id' => $provider->id]]);
    }

    /**
     * What the provider form sends: the provider as it stands, with changes.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function form(OidcProvider $provider, array $changes = []): array
    {
        return [
            'name' => $provider->name,
            'issuer' => $provider->issuer,
            'clientId' => $provider->client_id,
            'clientSecret' => '',
            'scopes' => $provider->scopes,
            'enabled' => $provider->enabled,
            'allowRegistration' => $provider->allow_registration,
            'trustEmail' => $provider->trust_email,
            ...$changes,
        ];
    }

    /**
     * What the form for a new provider sends.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function newForm(array $changes = []): array
    {
        return [
            'name' => 'Acme ID',
            'issuer' => 'https://id.example.com',
            'clientId' => 'wag-run',
            'clientSecret' => 'shh-secret',
            'scopes' => 'openid email profile',
            ...$changes,
        ];
    }

    public function test_org_admins_add_a_provider_with_an_encrypted_secret(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->post(route('admin.sign-in-providers.store'), $this->newForm(['issuer' => 'https://id.example.com/']))
            ->assertSessionHasNoErrors();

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

        $shown = null;
        $newProviderId = null;
        $this->actingAs($admin)->get(route('admin.sign-in-providers'))->assertInertia(function (Assert $page) use (&$shown, &$newProviderId) {
            $page->component('admin/sign-in-providers')->has('newProvider.callbackUrl')->has('newProvider.id');
            $shown = $page->toArray()['props']['newProvider']['callbackUrl'];
            $newProviderId = $page->toArray()['props']['newProvider']['id'];
        });
        $this->assertMatchesRegularExpression('#/auth/oidc/[0-9a-f-]{36}/callback$#', $shown);

        $this->actingAs($admin)->post(route('admin.sign-in-providers.store'), $this->newForm([
            'name' => 'Okta',
            'issuer' => 'https://acme.okta.com',
            'clientSecret' => 'shh',
            'newProviderId' => $newProviderId,
        ]))->assertSessionHasNoErrors();

        $saved = $this->organization()->oidcProviders()->sole();
        $this->assertSame($shown, route('oidc.callback', $saved));
        $this->assertStringEndsWith('/auth/oidc/'.$saved->id.'/callback', $shown);
    }

    public function test_two_providers_in_one_organization_cant_share_a_name(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        OidcProvider::factory()->for($this->organization())->create(['name' => 'Okta']);
        $other = OidcProvider::factory()->for($this->organization())->create(['name' => 'Entra ID']);

        $this->actingAs($admin)->post(route('admin.sign-in-providers.store'), $this->newForm(['name' => 'Okta', 'issuer' => 'https://acme.okta.com', 'clientSecret' => 'shh']))
            ->assertSessionHasErrors(['name' => 'Another provider already uses this name.']);

        $this->actingAs($admin)->put(route('admin.sign-in-provider.update', $other), $this->form($other, ['name' => 'Okta']))
            ->assertSessionHasErrors('name');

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

        $this->actingAs($admin)->put(route('admin.sign-in-provider.update', $provider), $this->form($provider, ['name' => 'Renamed']))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $provider->identities()->count());

        $this->actingAs($admin)->put(route('admin.sign-in-provider.update', $provider), $this->form($provider->refresh(), ['issuer' => 'https://new.example.com/']))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, $provider->identities()->count());
        $this->assertModelExists($otherLink);
        $this->assertModelExists($user);
        $this->assertTrue($user->isActiveIn($this->organization()));
        $this->assertContains(['changed' => ['issuer'], 'links_cleared' => 1], AuditLog::query()->where('action', 'oidc_provider.updated')->pluck('metadata')->all());
    }

    public function test_the_issuer_must_be_https(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->post(route('admin.sign-in-providers.store'), $this->newForm(['name' => 'Plain', 'issuer' => 'http://id.example.com', 'clientSecret' => 'shh']))
            ->assertSessionHasErrors('issuer');

        $this->assertSame(0, OidcProvider::count());
    }

    public function test_plain_http_on_localhost_is_accepted_only_on_a_self_hosted_install(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $form = fn () => $this->actingAs($admin)->post(route('admin.sign-in-providers.store'), $this->newForm(['name' => 'Local', 'issuer' => 'http://localhost:9000', 'clientSecret' => 'shh']));

        config(['app.self_hosted' => false]);
        $form()->assertSessionHasErrors('issuer');
        $this->assertSame(0, OidcProvider::count());

        config(['app.self_hosted' => true]);
        $form()->assertSessionHasNoErrors();
        $this->assertSame(1, OidcProvider::count());
    }

    public function test_editing_keeps_the_secret_and_the_redirect_uri_when_left_alone(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create(['name' => 'Acme ID', 'client_secret' => 'original']);

        $this->actingAs($admin)->get(route('admin.sign-in-provider', $provider))
            ->assertInertia(fn (Assert $page) => $page->component('admin/sign-in-provider')->missing('provider.clientSecret')->missing('form.clientSecret'));

        $this->actingAs($admin)->put(route('admin.sign-in-provider.update', $provider), $this->form($provider, ['name' => 'Acme Identity']))
            ->assertSessionHasNoErrors();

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

        $this->actingAs($admin)->get(route('admin.sign-in-providers'))->assertInertia(fn (Assert $page) => $page
            ->component('admin/sign-in-providers')
            ->where('providers.0.name', 'Acme ID')
            ->where('providers.0.delegatedAccesses', 2)
            ->where('providers.0.linkedUsers', 2)
            ->where('providers.0.ready', 1)
            ->where('providers.1.name', 'Other ID')
            ->where('providers.1.delegatedAccesses', 0));
    }

    public function test_a_providers_switch_asks_first_then_turns_it_off_and_the_old_delegated_access_address_opens_its_section(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create(['name' => 'Acme ID']);

        $this->assertSame('Turn off Acme ID?', __('admin.sign_in_providers.turn_off_name', ['name' => 'Acme ID']));
        $this->assertSame('Turn on Acme ID?', __('admin.sign_in_providers.turn_on_name', ['name' => 'Acme ID']));
        $this->actingAs($admin)->get(route('admin.sign-in-provider', $provider))
            ->assertInertia(fn (Assert $page) => $page->where('provider.name', 'Acme ID')->where('provider.enabled', true));

        $this->actingAs($admin)->patch(route('admin.sign-in-provider.enabled', $provider), ['enabled' => false])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)->get(route('admin.sign-in-provider', $provider))
            ->assertInertia(fn (Assert $page) => $page->where('provider.enabled', false));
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

        $this->actingAs($admin)->get(route('admin.sign-in-provider', $provider))->assertInertia(fn (Assert $page) => $page
            ->where('selfHosted', false)
            ->where('domains.0.domain', 'pending.example')
            ->where('domains.0.verified', false));

        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com', 'verified_at' => now()]);

        $this->assertSame('Remove verified domain', __('admin.sign_in_providers.remove_verified_domain'));
        $this->assertSame(
            'Remove acme.com from Acme ID? If Acme ID has other domains, people with acme.com addresses can no longer sign in with it. Adding it back means verifying it again with a DNS record.',
            __('admin.sign_in_providers.remove_domain_name_from_provider_hosted', ['domain' => 'acme.com', 'provider' => 'Acme ID']),
        );
        $this->actingAs($admin)->get(route('admin.sign-in-provider', $provider))->assertInertia(fn (Assert $page) => $page
            ->where('selfHosted', false)
            ->where('domains.0.domain', 'acme.com')
            ->where('domains.0.verified', true)
            ->where('domains.1.domain', 'pending.example')
            ->where('domains.1.verified', false));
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

        $this->actingAs($admin)->get(route('admin.sign-in-providers'))->assertInertia(fn (Assert $page) => $page
            ->where('providers.0.name', 'Acme ID')
            ->where('providers.0.slug', 'acme-id')
            ->where('providers.0.url', route('admin.sign-in-provider', $provider)));

        $this->actingAs($admin)->get(route('admin.sign-in-provider', $provider))->assertInertia(fn (Assert $page) => $page
            ->component('admin/sign-in-provider')
            ->where('provider.name', 'Acme ID')
            ->has('domains', 0));

        $this->actingAs($admin)->post(route('admin.sign-in-provider.domains.store', $provider), ['newDomain' => ' @Acme.COM '])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)->get(route('admin.sign-in-provider', $provider))->assertInertia(fn (Assert $page) => $page
            ->has('domains', 1)
            ->where('domains.0.domain', 'acme.com'));

        $this->assertSame(['acme.com'], $provider->domains()->pluck('domain')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'oidc_provider.domain_added', 'subject_label' => 'acme.com']);
    }

    public function test_a_domain_belongs_to_one_provider_and_must_look_like_a_domain(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $okta = OidcProvider::factory()->for($this->organization())->create(['name' => 'Okta']);
        $entra = OidcProvider::factory()->for($this->organization())->create();
        OidcDomain::factory()->for($okta, 'provider')->create(['domain' => 'acme.com']);

        $this->actingAs($admin)->post(route('admin.sign-in-provider.domains.store', $entra), ['newDomain' => 'ACME.com'])
            ->assertSessionHasErrors(['newDomain' => 'acme.com already belongs to Okta.']);

        $this->actingAs($admin)->post(route('admin.sign-in-provider.domains.store', $entra), ['newDomain' => 'not a domain'])
            ->assertSessionHasErrors(['newDomain' => 'Enter a domain, such as acme.com.']);

        $this->assertSame(1, OidcDomain::count());
    }

    public function test_the_providers_table_shows_the_first_domain_and_how_many_more(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();
        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'beta.example']);
        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'alpha.example']);

        $this->actingAs($admin)->get(route('admin.sign-in-providers'))->assertInertia(fn (Assert $page) => $page
            ->where('providers.0.firstDomain', 'alpha.example')
            ->where('providers.0.moreDomains', 1));
    }

    public function test_org_admins_remove_a_domain(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();
        $domain = OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com']);

        $this->actingAs($admin)->delete(route('admin.sign-in-provider.domains.destroy', [$provider, $domain->id]));

        $this->assertModelMissing($domain);
        $this->assertDatabaseHas('audit_logs', ['action' => 'oidc_provider.domain_deleted', 'subject_label' => 'acme.com']);
    }

    public function test_deleting_a_provider_deletes_its_domains(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();
        $domain = OidcDomain::factory()->for($provider, 'provider')->create();

        $this->actingAs($admin)->delete(route('admin.sign-in-provider.destroy', $provider))->assertRedirect(route('admin.sign-in-providers'));

        $this->assertModelMissing($domain);
    }

    public function test_members_cannot_add_email_domains(): void
    {
        $member = User::factory()->orgMember()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();

        $this->actingAs($member)->get(route('admin.sign-in-provider', $provider))->assertForbidden();
        $this->actingAs($member)->post(route('admin.sign-in-provider.domains.store', $provider), ['newDomain' => 'acme.com'])->assertForbidden();

        $this->assertSame(0, OidcDomain::count());
    }

    public function test_creating_accounts_for_new_people_needs_an_email_domain(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();

        $this->actingAs($admin)->put(route('admin.sign-in-provider.update', $provider), $this->form($provider, ['allowRegistration' => true]))
            ->assertSessionHasErrors('allowRegistration');

        $this->assertFalse($provider->refresh()->allow_registration);

        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com']);

        $this->actingAs($admin)->put(route('admin.sign-in-provider.update', $provider), $this->form($provider, ['allowRegistration' => true]))
            ->assertSessionHasNoErrors();

        $this->assertTrue($provider->refresh()->allow_registration);
    }

    public function test_a_new_provider_cant_create_accounts_until_it_has_a_domain(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->post(route('admin.sign-in-providers.store'), $this->newForm(['allowRegistration' => true]))
            ->assertSessionHasErrors('allowRegistration');

        $this->assertSame(0, OidcProvider::count());
    }

    public function test_the_create_accounts_switch_is_off_limits_until_the_provider_has_a_domain(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();

        $this->actingAs($admin)->get(route('admin.sign-in-providers'))->assertInertia(fn (Assert $page) => $page
            ->where('newProvider.createAccountsHint', 'Add the provider, then add an email domain in its Email domains section to turn this on.'));

        $this->actingAs($admin)->get(route('admin.sign-in-provider', $provider))->assertInertia(fn (Assert $page) => $page
            ->where('canCreateAccounts', false)
            ->where('createAccountsHint', 'Add an email domain in the provider\'s Email domains section to turn this on. Only people on its domains get an account.'));

        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com']);

        $this->actingAs($admin)->get(route('admin.sign-in-provider', $provider))->assertInertia(fn (Assert $page) => $page
            ->where('canCreateAccounts', true));
    }

    public function test_on_the_hosted_version_creating_accounts_needs_a_verified_domain(): void
    {
        config(['app.self_hosted' => false]);
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();
        $domain = OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com', 'verified_at' => null]);

        $this->actingAs($admin)->get(route('admin.sign-in-provider', $provider))->assertInertia(fn (Assert $page) => $page
            ->where('canCreateAccounts', false)
            ->where('createAccountsHint', 'Add and verify an email domain in the provider\'s Email domains section to turn this on. Only people on its verified domains get an account.'));

        $this->actingAs($admin)->put(route('admin.sign-in-provider.update', $provider), $this->form($provider, ['allowRegistration' => true]))
            ->assertSessionHasErrors('allowRegistration');

        $this->assertFalse($provider->refresh()->allow_registration);

        $domain->update(['verified_at' => now()]);

        $this->actingAs($admin)->put(route('admin.sign-in-provider.update', $provider), $this->form($provider, ['allowRegistration' => true]))
            ->assertSessionHasNoErrors();

        $this->assertTrue($provider->refresh()->allow_registration);
    }

    public function test_a_provider_that_creates_accounts_can_still_be_saved_after_its_domain_loses_verification(): void
    {
        config(['app.self_hosted' => false]);
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->allowingRegistration()->create();
        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com', 'verified_at' => null]);

        $this->actingAs($admin)->put(route('admin.sign-in-provider.update', $provider), $this->form($provider, ['name' => 'Renamed']))
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)->put(route('admin.sign-in-provider.update', $provider), $this->form($provider->refresh(), ['allowRegistration' => false]))
            ->assertSessionHasNoErrors();

        $this->assertFalse($provider->refresh()->allow_registration);
    }

    public function test_the_only_provider_a_managed_account_can_use_cant_be_turned_off_or_deleted(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create(['name' => 'Acme ID']);
        User::factory()->managedBy($this->organization())->create(['name' => 'Cy', 'email' => 'cy@contractor.example']);
        $refusal = 'This would leave Cy with no way to sign in. Add or turn on a sign-in provider that accepts their email address, or deactivate them, first.';

        $this->actingAs($admin)->patch(route('admin.sign-in-provider.enabled', $provider), ['enabled' => false])
            ->assertSessionHasErrors(['enabled' => $refusal])
            ->assertInertiaFlash('toast.variant', 'danger');

        $this->actingAs($admin)->delete(route('admin.sign-in-provider.destroy', $provider))
            ->assertInertiaFlash('toast.text', $refusal);

        $this->assertTrue($provider->refresh()->enabled);
        $this->assertModelExists($provider);

        OidcProvider::factory()->for($this->organization())->create(['name' => 'Replacement']);

        $this->actingAs($admin)->delete(route('admin.sign-in-provider.destroy', $provider));

        $this->assertModelMissing($provider);
    }

    public function test_a_provider_nobody_depends_on_can_be_turned_off_and_deleted(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->create();

        $this->actingAs($admin)->patch(route('admin.sign-in-provider.enabled', $provider), ['enabled' => false])
            ->assertSessionHasNoErrors();

        $this->assertFalse($provider->refresh()->enabled);

        $this->actingAs($admin)->delete(route('admin.sign-in-provider.destroy', $provider));

        $this->assertModelMissing($provider);
    }

    public function test_a_domain_that_would_leave_someone_with_no_way_in_isnt_added(): void
    {
        $this->organization()->update(['password_sign_in' => false]);
        $admin = User::factory()->orgAdmin()->create(['name' => 'Ada', 'email' => 'ada@acme.com']);
        User::factory()->orgMember()->create(['name' => 'Dana', 'email' => 'dana@consulting.example']);
        $provider = OidcProvider::factory()->for($this->organization())->create();
        $add = fn (string $domain) => $this->signedInThrough($provider)->actingAs($admin)->post(route('admin.sign-in-provider.domains.store', $provider), ['newDomain' => $domain]);

        $add('acme.com')
            ->assertSessionHasErrors(['newDomain' => 'This would leave Dana with no way to sign in. Add or turn on a sign-in provider that accepts their email address, or deactivate them, first.']);

        $this->assertSame(0, OidcDomain::count());

        $add('consulting.example')->assertSessionHasErrors('newDomain');
        $this->assertSame(0, OidcDomain::count());

        OidcProvider::factory()->for($this->organization())->create(['name' => 'Consultants']);

        $add('acme.com')->assertSessionHasNoErrors();
        $this->assertSame(['acme.com'], $provider->domains()->pluck('domain')->all());
    }

    public function test_only_people_a_new_domain_would_leave_out_stop_it(): void
    {
        $this->organization()->update(['password_sign_in' => false]);
        $admin = User::factory()->orgAdmin()->create(['email' => 'ada@acme.com']);
        User::factory()->orgMember()->create(['email' => 'dana@consulting.example']);
        $provider = OidcProvider::factory()->for($this->organization())->create();
        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com']);

        $this->signedInThrough($provider)->actingAs($admin)->post(route('admin.sign-in-provider.domains.store', $provider), ['newDomain' => 'acme.io'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['acme.com', 'acme.io'], $provider->domains()->orderBy('domain')->pluck('domain')->all());
    }

    public function test_removing_a_providers_last_domain_stops_it_creating_accounts(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $provider = OidcProvider::factory()->for($this->organization())->allowingRegistration()->create();
        $first = OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com']);
        $last = OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.io']);

        $this->actingAs($admin)->delete(route('admin.sign-in-provider.domains.destroy', [$provider, $first->id]));

        $this->assertTrue($provider->refresh()->allow_registration);

        $this->actingAs($admin)->delete(route('admin.sign-in-provider.domains.destroy', [$provider, $last->id]));

        $this->assertFalse($provider->refresh()->allow_registration);
    }
}
