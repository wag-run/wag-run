<?php

namespace Tests\Feature\Auth;

use App\Enums\OrgRole;
use App\Enums\WorkspaceRole;
use App\Listeners\RememberSignInMethod;
use App\Models\AuditLog;
use App\Models\DelegatedAccess;
use App\Models\Invitation;
use App\Models\OidcDomain;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\Invitations;
use App\Support\HostResolver;
use App\Support\OidcClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OidcSignInTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://id.example.com';

    private OidcProvider $provider;

    /**
     * Claims the fake provider puts in the next ID token.
     *
     * @var array<string, mixed>
     */
    private array $tokenClaims = [];

    /**
     * What the fake provider's userinfo endpoint answers.
     *
     * @var array<string, mixed>
     */
    private array $userInfo = ['sub' => 'user-1', 'name' => 'From Userinfo'];

    protected function setUp(): void
    {
        parent::setUp();

        $organization = Organization::factory()->create();
        $this->provider = OidcProvider::factory()->for($organization)->create(['name' => 'Acme ID', 'issuer' => self::ISSUER, 'client_id' => 'wag-run']);

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            /** @var array<string, list<string>> */
            public array $answers = [
                'id.example.com' => ['93.184.215.14'],
                'internal.example.com' => ['10.0.0.5'],
            ];

            public function resolve(string $host): array
            {
                return $this->answers[$host] ?? [];
            }
        });

        Http::fake([
            self::ISSUER.'/.well-known/openid-configuration' => Http::response([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER.'/authorize',
                'token_endpoint' => self::ISSUER.'/token',
                'userinfo_endpoint' => self::ISSUER.'/userinfo',
            ]),
            self::ISSUER.'/token' => fn () => Http::response(['id_token' => $this->idToken($this->tokenClaims), 'access_token' => 'access-123', 'refresh_token' => 'refresh-123', 'token_type' => 'Bearer']),
            self::ISSUER.'/userinfo' => fn () => Http::response($this->userInfo),
        ]);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function idToken(array $claims): string
    {
        return OidcClient::base64UrlEncode('{"alg":"RS256"}').'.'.OidcClient::base64UrlEncode((string) json_encode($claims)).'.signature';
    }

    /**
     * Start the sign-in, then come back from the provider with the given claims.
     *
     * @param  array<string, mixed>  $claims
     * @param  array<string, string>  $callbackOverrides
     */
    private function signInWith(array $claims = [], array $callbackOverrides = []): TestResponse
    {
        $redirect = $this->get(route('oidc.redirect', $this->provider));
        parse_str((string) parse_url((string) $redirect->headers->get('Location'), PHP_URL_QUERY), $authorization);

        $this->tokenClaims = [
            'iss' => self::ISSUER,
            'aud' => 'wag-run',
            'sub' => 'user-1',
            'exp' => time() + 300,
            'iat' => time(),
            'nonce' => $authorization['nonce'],
            'email' => 'ada@example.com',
            'email_verified' => true,
            'name' => 'Ada Lovelace',
            ...$claims,
        ];

        return $this->get(route('oidc.callback', [$this->provider, 'code' => 'code-xyz', 'state' => $authorization['state'], ...$callbackOverrides]));
    }

    /**
     * Invite an email, to the provider's organization unless another is given,
     * and return the invitation's token.
     */
    private function invite(string $email = 'ada@example.com', ?Workspace $workspace = null, OrgRole $orgRole = OrgRole::Member, ?Organization $organization = null): string
    {
        Notification::fake();

        [, $token] = app(Invitations::class)->invite($organization ?? $this->provider->organization, $email, User::factory()->create(), $orgRole, $workspace, $workspace ? WorkspaceRole::Editor : null);

        return $token;
    }

    public function test_the_redirect_sends_the_user_to_the_provider_with_pkce_state_and_nonce(): void
    {
        $response = $this->get(route('oidc.redirect', $this->provider));

        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith(self::ISSUER.'/authorize?', $location);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('wag-run', $query['client_id']);
        $this->assertSame(route('oidc.callback', $this->provider), $query['redirect_uri']);
        $this->assertSame('openid email profile', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $session = session('oidc.request');
        $this->assertSame($session['state'], $query['state']);
        $this->assertSame($session['nonce'], $query['nonce']);
        $this->assertSame(OidcClient::base64UrlEncode(hash('sha256', $session['verifier'], true)), $query['code_challenge']);
    }

    public function test_a_provider_with_delegated_access_asks_for_offline_access_and_keeps_the_refresh_token(): void
    {
        DelegatedAccess::factory()->for($this->provider, 'provider')->create();
        $user = User::factory()->orgMember()->create();
        $identity = OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $user->id, 'subject' => 'user-1']);

        parse_str((string) parse_url((string) $this->get(route('oidc.redirect', $this->provider))->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('openid email profile offline_access', $query['scope']);

        $this->signInWith()->assertRedirect(route('dashboard'));

        $this->assertSame('refresh-123', $identity->fresh()->refresh_token);
        $this->assertDatabaseMissing('oidc_identities', ['refresh_token' => 'refresh-123']);
    }

    public function test_a_provider_without_delegated_access_keeps_nothing_of_the_sign_in(): void
    {
        $user = User::factory()->orgMember()->create();
        $identity = OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $user->id, 'subject' => 'user-1']);

        $this->signInWith()->assertRedirect(route('dashboard'));

        $this->assertNull($identity->fresh()->refresh_token);
    }

    public function test_a_user_already_linked_to_the_subject_is_signed_in(): void
    {
        $user = User::factory()->orgMember()->create(['email' => 'someone-else@example.com']);
        OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $user->id, 'subject' => 'user-1']);

        $this->signInWith()->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertSame(
            ['method' => 'oidc', 'provider' => 'Acme ID'],
            AuditLog::query()->where('action', 'auth.signed_in')->sole()->metadata,
        );
        Http::assertSent(fn (Request $request) => $request->url() === self::ISSUER.'/token'
            && $request['code'] === 'code-xyz'
            && $request['code_verifier'] !== null
            && $request->hasHeader('Authorization'));
    }

    public function test_a_sign_in_through_a_provider_outlasts_the_session_even_where_password_sign_in_is_off(): void
    {
        $this->provider->organization->update(['password_sign_in' => false]);
        $user = User::factory()->orgMember()->create();
        OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $user->id, 'subject' => 'user-1']);
        $signedIn = $this->signInWith();
        $recaller = Auth::guard('web')->getRecallerName();

        $this->endSession()
            ->withCookie($recaller, (string) $signedIn->getCookie($recaller)?->getValue())
            ->withCookie(RememberSignInMethod::COOKIE, (string) $signedIn->getCookie(RememberSignInMethod::COOKIE)?->getValue())
            ->get(route('dashboard'))
            ->assertSessionHas(RememberSignInMethod::SESSION_KEY, ['method' => 'oidc', 'provider_id' => $this->provider->id])
            ->assertRedirectContains('/w/');

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_provider_cookie_from_before_the_remember_me_token_changed_counts_for_nothing(): void
    {
        $this->provider->organization->update(['password_sign_in' => false]);
        $user = User::factory()->orgMember()->create();
        OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $user->id, 'subject' => 'user-1']);
        $signedIn = $this->signInWith();
        $user->refresh()->setRememberToken('a-later-token');
        $user->save();

        $this->endSession()
            ->withCookie(Auth::guard('web')->getRecallerName(), $user->id.'|a-later-token|'.$user->getAuthPassword())
            ->withCookie(RememberSignInMethod::COOKIE, (string) $signedIn->getCookie(RememberSignInMethod::COOKIE)?->getValue())
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    /**
     * Forget the session and who it signed in, as when the session expires,
     * leaving only what the browser keeps in its cookies.
     */
    private function endSession(): static
    {
        $this->flushSession();
        Auth::forgetGuards();

        return $this;
    }

    public function test_a_verified_email_links_the_sign_in_to_the_existing_account(): void
    {
        $user = User::factory()->orgMember()->create(['email' => 'Ada@example.com']);

        $this->signInWith()->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('oidc_identities', ['oidc_provider_id' => $this->provider->id, 'subject' => 'user-1', 'user_id' => $user->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.oidc_linked', 'user_id' => $user->id]);
    }

    public function test_an_unverified_email_is_not_linked_to_an_existing_account_unless_the_provider_is_trusted(): void
    {
        $user = User::factory()->orgMember()->create(['email' => 'ada@example.com']);

        $this->signInWith(['email_verified' => false])->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->provider->update(['trust_email' => true]);

        $this->signInWith(['email_verified' => false])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_account_that_has_not_verified_its_email_is_not_linked_and_gets_no_invitations(): void
    {
        $squatter = User::factory()->unverified()->create(['email' => 'ada@example.com']);
        $this->invite();

        $this->signInWith()->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseMissing('oidc_identities', ['user_id' => $squatter->id]);
        $this->assertNull($squatter->membershipIn($this->provider->organization_id));
    }

    public function test_new_people_get_a_member_account_only_when_the_provider_allows_registration_and_has_domains(): void
    {
        $this->signInWith()->assertRedirect(route('login'))->assertSessionHasErrors(['email' => 'There is no account for this sign-in. Ask an admin to invite you.']);

        $this->provider->update(['allow_registration' => true]);

        $this->signInWith()->assertRedirect(route('login'))->assertSessionHasErrors(['email' => 'There is no account for this sign-in. Ask an admin to invite you.']);
        $this->assertSame(0, User::count());

        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'example.com']);

        $this->signInWith(['name' => null])->assertRedirect(route('dashboard'));

        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('ada@example.com', $user->email);
        $this->assertSame('From Userinfo', $user->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertFalse($user->isOrgAdmin());
        $this->assertSame(["From's workspace"], $user->accessibleWorkspaces()->pluck('name')->all());
    }

    public function test_someone_who_already_uses_wag_run_joins_when_the_provider_creates_accounts(): void
    {
        config(['app.self_hosted' => false]);
        $this->provider->update(['allow_registration' => true]);
        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'example.com', 'verified_at' => now()]);
        $other = Organization::factory()->create();
        $shared = User::factory()->create(['email' => 'ada@example.com']);
        $shared->organizations()->attach($other, ['role' => 'admin']);

        $this->signInWith()->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($shared);
        $this->assertSame(OrgRole::Member, $shared->membershipIn($this->provider->organization_id)?->role);
        $this->assertSame(OrgRole::Admin, $shared->membershipIn($other)?->role);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.oidc_joined', 'subject_id' => $shared->id, 'organization_id' => $this->provider->organization_id]);
    }

    public function test_someone_who_already_uses_wag_run_is_told_to_get_an_invitation_when_the_provider_creates_no_accounts(): void
    {
        config(['app.self_hosted' => false]);
        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'example.com', 'verified_at' => now()]);
        User::factory()->create(['email' => 'ada@example.com'])->organizations()->attach(Organization::factory()->create(), ['role' => 'member']);

        $this->signInWith()->assertRedirect(route('login'))->assertSessionHasErrors(['email' => 'There is no account for this sign-in. Ask an admin to invite you.']);

        $this->assertGuest();
        $this->assertSame(0, OidcIdentity::count());
    }

    public function test_someone_removed_from_the_organization_rejoins_only_while_the_provider_creates_accounts(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $user->id, 'subject' => 'user-1']);

        $this->signInWith()->assertRedirect(route('login'))->assertSessionHasErrors(['email' => 'There is no account for this sign-in. Ask an admin to invite you.']);

        $this->provider->update(['allow_registration' => true]);
        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'example.com']);

        $this->signInWith()->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->isActiveIn($this->provider->organization_id));
    }

    public function test_a_provider_with_email_domains_that_shares_no_email_says_so(): void
    {
        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'example.com']);

        $this->signInWith(['email' => null])->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => "Acme ID did not share an email address, which is needed to sign you in. Ask an admin to check the provider's scopes."]);
    }

    public function test_userinfo_fills_in_what_the_id_token_leaves_out_but_never_overrides_it(): void
    {
        $this->userInfo = ['sub' => 'user-1', 'email' => 'other@example.com', 'email_verified' => true, 'name' => 'From Userinfo'];
        $this->provider->update(['allow_registration' => true]);
        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'example.com']);

        $this->signInWith(['name' => null])->assertRedirect(route('dashboard'));

        $user = User::sole();
        $this->assertSame('From Userinfo', $user->name);
        $this->assertSame('ada@example.com', $user->email);
    }

    public function test_userinfo_for_another_subject_is_ignored(): void
    {
        $this->userInfo = ['sub' => 'someone-else', 'name' => 'Not Ada'];
        $this->provider->update(['allow_registration' => true]);
        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'example.com']);

        $this->signInWith(['name' => null])->assertRedirect(route('dashboard'));

        $this->assertSame('ada', User::sole()->name);
    }

    public function test_a_sign_in_reads_the_providers_domains_once(): void
    {
        config(['app.self_hosted' => false]);
        $this->provider->update(['allow_registration' => true]);
        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'example.com', 'verified_at' => now()]);
        $redirect = $this->get(route('oidc.redirect', $this->provider));
        parse_str((string) parse_url((string) $redirect->headers->get('Location'), PHP_URL_QUERY), $authorization);
        $this->tokenClaims = ['iss' => self::ISSUER, 'aud' => 'wag-run', 'sub' => 'user-1', 'exp' => time() + 300, 'nonce' => $authorization['nonce'], 'email' => 'ada@example.com', 'email_verified' => true, 'name' => 'Ada'];

        $domainQueries = 0;
        DB::listen(function ($query) use (&$domainQueries) {
            $domainQueries += str_contains($query->sql, '"oidc_domains"') ? 1 : 0;
        });

        $this->get(route('oidc.callback', [$this->provider, 'code' => 'code-xyz', 'state' => $authorization['state']]))->assertRedirect(route('dashboard'));

        $this->assertSame(1, $domainQueries);
    }

    public function test_deactivated_users_cannot_sign_in(): void
    {
        User::factory()->deactivated()->create(['email' => 'ada@example.com']);

        $this->signInWith()->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidTokens(): array
    {
        return [
            'another issuer' => [['iss' => 'https://evil.example.com']],
            'another audience' => [['aud' => 'someone-else']],
            'expired' => [['exp' => time() - 3600]],
            'a replayed nonce' => [['nonce' => 'not-the-one-we-sent']],
        ];
    }

    #[DataProvider('invalidTokens')]
    public function test_an_id_token_that_fails_a_check_is_refused(array $claims): void
    {
        User::factory()->orgMember()->create(['email' => 'ada@example.com']);

        $this->signInWith($claims)->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_a_callback_whose_state_does_not_match_is_refused_without_calling_the_provider(): void
    {
        User::factory()->orgMember()->create(['email' => 'ada@example.com']);

        $this->signInWith(callbackOverrides: ['state' => 'forged'])->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
        Http::assertNotSent(fn (Request $request) => $request->url() === self::ISSUER.'/token');
    }

    public function test_disabled_providers_are_not_offered_and_cannot_be_used(): void
    {
        User::factory()->create(['email' => 'ada@example.com'])->organizations()->attach($this->provider->organization_id, ['role' => 'member']);
        $this->withSession(['login.email' => 'ada@example.com']);

        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('providers.0.name', 'Acme ID'));

        $this->provider->update(['enabled' => false]);

        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->has('providers', 0));
        $this->get(route('oidc.redirect', $this->provider))->assertNotFound();
    }

    public function test_providers_are_addressed_by_their_id(): void
    {
        $this->assertStringEndsWith('/auth/oidc/'.$this->provider->id.'/redirect', route('oidc.redirect', $this->provider));

        $this->get('/auth/oidc/acme-id/redirect')->assertNotFound();
        $this->get('/auth/oidc/'.(new OidcProvider)->newUniqueId().'/callback')->assertNotFound();
    }

    public function test_the_email_typed_on_the_sign_in_page_goes_to_the_provider_as_a_login_hint(): void
    {
        $location = (string) $this->withSession(['login.email' => 'ada@example.com'])
            ->get(route('oidc.redirect', $this->provider))
            ->headers->get('Location');

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertSame('ada@example.com', $query['login_hint']);
    }

    public function test_a_provider_with_email_domains_accepts_addresses_on_them_in_any_case(): void
    {
        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'example.com']);
        $user = User::factory()->orgMember()->create(['email' => 'ada@example.com']);

        $this->signInWith(['email' => 'Ada@Example.COM'])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_provider_with_email_domains_turns_away_other_addresses_even_for_linked_people(): void
    {
        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'acme.com']);
        $user = User::factory()->orgMember()->create(['email' => 'ada@example.com']);
        OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $user->id, 'subject' => 'user-1']);

        $this->signInWith()
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => "Acme ID doesn't accept this email address. Ask an admin how you should sign in."]);

        $this->assertGuest();
    }

    public function test_signing_in_through_a_provider_switches_to_the_providers_organization(): void
    {
        $other = Organization::factory()->create();
        $user = User::factory()->create(['email' => 'ada@example.com', 'current_organization_id' => $other->id]);
        $user->organizations()->attach($other, ['role' => 'member']);
        $user->organizations()->attach($this->provider->organization_id, ['role' => 'member']);
        OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $user->id, 'subject' => 'user-1']);

        $this->signInWith()->assertRedirect(route('dashboard'));

        $this->assertSame($this->provider->organization_id, $user->refresh()->current_organization_id);
    }

    public function test_someone_deactivated_in_the_providers_organization_is_refused_even_if_active_elsewhere(): void
    {
        $other = Organization::factory()->create();
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $user->organizations()->attach($other, ['role' => 'member']);
        $user->organizations()->attach($this->provider->organization_id, ['role' => 'member', 'deactivated_at' => now()]);
        OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $user->id, 'subject' => 'user-1']);

        $this->signInWith()->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_on_the_hosted_version_a_provider_only_speaks_for_emails_on_its_verified_domains(): void
    {
        config(['app.self_hosted' => false]);
        $this->provider->update(['allow_registration' => true, 'trust_email' => true]);
        $domain = OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'example.com']);

        $this->signInWith()->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertSame(0, User::count());

        $domain->update(['verified_at' => now()]);

        $this->signInWith()->assertRedirect(route('dashboard'));
        $this->assertSame('ada@example.com', User::sole()->email);
    }

    public function test_signing_in_accepts_every_pending_invitation_to_the_providers_organization(): void
    {
        $first = Workspace::factory()->for($this->provider->organization)->create();
        $second = Workspace::factory()->for($this->provider->organization)->create();
        $this->invite();
        $this->invite(workspace: $first);
        $this->invite(workspace: $second);

        $this->signInWith()->assertRedirect(route('dashboard'));

        $user = User::firstWhere('email', 'ada@example.com');
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertSame(OrgRole::Member, $user->orgRole());
        $this->assertSame(WorkspaceRole::Editor, $user->roleIn($first));
        $this->assertSame(WorkspaceRole::Editor, $user->roleIn($second));
        $this->assertSame($second->id, $user->current_workspace_id);
        $this->assertSame(0, Invitation::query()->pending()->count());
    }

    public function test_someone_with_an_account_elsewhere_joins_from_the_invitation_page_and_lands_on_the_dashboard(): void
    {
        $other = Organization::factory()->create();
        $user = User::factory()->create(['email' => 'ada@example.com', 'current_organization_id' => $other->id]);
        $user->organizations()->attach($other, ['role' => 'member']);
        $workspace = Workspace::factory()->for($this->provider->organization)->create();
        $token = $this->invite(workspace: $workspace);

        $this->get(route('invitations.show', $token))->assertInertia(fn (Assert $page) => $page->component('public/invitation')->where('providers.0.name', 'Acme ID'));

        $this->signInWith()->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertSame(WorkspaceRole::Editor, $user->refresh()->roleIn($workspace));
        $this->assertSame($this->provider->organization_id, $user->current_organization_id);
    }

    public function test_an_unverified_email_accepts_no_invitation(): void
    {
        $token = $this->invite();

        $this->signInWith(['email_verified' => false])->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertNull(User::firstWhere('email', 'ada@example.com'));
        $this->assertTrue(Invitation::findByToken($token)->isPending());
    }

    public function test_invitations_to_other_organizations_stay_pending(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $user->organizations()->attach($this->provider->organization_id, ['role' => 'member']);
        $token = $this->invite(organization: Organization::factory()->create());

        $this->signInWith()->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertTrue(Invitation::findByToken($token)->isPending());
    }

    public function test_on_the_hosted_version_a_provider_on_its_verified_domain_links_the_shared_account(): void
    {
        config(['app.self_hosted' => false]);
        $this->provider->update(['trust_email' => true]);
        OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'example.com', 'verified_at' => now()]);
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $user->organizations()->attach($this->provider->organization_id, ['role' => 'member']);

        $this->signInWith()->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertFalse($user->refresh()->isManaged());
    }

    public function test_on_the_hosted_version_an_invitation_off_the_providers_domains_gets_a_managed_account(): void
    {
        config(['app.self_hosted' => false]);
        $this->provider->update(['trust_email' => true]);
        $other = Organization::factory()->create();
        $shared = User::factory()->create(['email' => 'ada@example.com']);
        $shared->organizations()->attach($other, ['role' => 'member']);
        $workspace = Workspace::factory()->for($this->provider->organization)->create();
        $this->invite(workspace: $workspace);

        $this->signInWith()->assertRedirect(route('dashboard'));

        $managed = User::query()->managedBy($this->provider->organization_id)->sole();
        $this->assertAuthenticatedAs($managed);
        $this->assertSame('ada@example.com', $managed->email);
        $this->assertTrue($managed->hasVerifiedEmail());
        $this->assertSame(WorkspaceRole::Editor, $managed->roleIn($workspace));
        $this->assertFalse($shared->refresh()->organizations()->whereKey($this->provider->organization_id)->exists());
        $this->assertDatabaseMissing('oidc_identities', ['user_id' => $shared->id]);

        // Sign out, and start the next request with a fresh guard, as a real one would.
        $this->post(route('logout'));
        $this->app['auth']->forgetGuards();
        $this->signInWith()->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($managed);
        $this->assertSame(1, User::query()->managedBy($this->provider->organization_id)->count());
    }

    public function test_on_the_hosted_version_a_member_off_the_providers_domains_moves_to_a_managed_account(): void
    {
        config(['app.self_hosted' => false]);
        $this->provider->update(['trust_email' => true]);
        $other = Organization::factory()->create();
        $workspace = Workspace::factory()->for($this->provider->organization)->create();
        $elsewhere = Workspace::factory()->for($other)->create();
        $shared = User::factory()->create(['email' => 'ada@example.com', 'current_organization_id' => $this->provider->organization_id]);
        $shared->organizations()->attach($this->provider->organization_id, ['role' => 'admin']);
        $shared->organizations()->attach($other, ['role' => 'member']);
        $shared->workspaces()->attach($workspace, ['role' => 'editor']);
        $shared->workspaces()->attach($elsewhere, ['role' => 'editor']);
        $workflow = Workflow::factory()->for($workspace)->create(['owner_id' => $shared->id]);
        $theirs = Workflow::factory()->for($elsewhere)->create(['owner_id' => $shared->id]);

        $this->signInWith()->assertRedirect(route('dashboard'));

        $managed = User::query()->managedBy($this->provider->organization_id)->sole();
        $this->assertAuthenticatedAs($managed);
        $this->assertSame(OrgRole::Admin, $managed->membershipIn($this->provider->organization_id)->role);
        $this->assertSame('editor', $managed->workspaces()->whereKey($workspace->id)->sole()->membership->role->value);
        $this->assertSame($managed->id, $workflow->refresh()->owner_id);

        $shared->refresh();
        $this->assertFalse($shared->organizations()->whereKey($this->provider->organization_id)->exists());
        $this->assertTrue($shared->isActiveIn($other));
        $this->assertSame(WorkspaceRole::Editor, $shared->roleIn($elsewhere));
        $this->assertSame($shared->id, $theirs->refresh()->owner_id);
        $this->assertNull($shared->current_organization_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.managed_account_moved', 'user_id' => $managed->id]);
    }

    public function test_a_provider_that_stops_owning_the_domain_moves_a_linked_person_to_a_managed_account(): void
    {
        config(['app.self_hosted' => false]);
        $this->provider->update(['trust_email' => true]);
        $domain = OidcDomain::factory()->for($this->provider, 'provider')->create(['domain' => 'example.com', 'verified_at' => now()]);
        $shared = User::factory()->create(['email' => 'ada@example.com']);
        $shared->organizations()->attach($this->provider->organization_id, ['role' => 'member']);
        OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $shared->id, 'subject' => 'user-1']);

        $domain->delete();
        $this->signInWith()->assertRedirect(route('dashboard'));

        $managed = User::query()->managedBy($this->provider->organization_id)->sole();
        $this->assertAuthenticatedAs($managed);
        $this->assertDatabaseHas('oidc_identities', ['subject' => 'user-1', 'user_id' => $managed->id]);
        $this->assertFalse($shared->refresh()->organizations()->whereKey($this->provider->organization_id)->exists());
    }

    public function test_on_the_hosted_version_an_unverified_email_gets_no_managed_account(): void
    {
        config(['app.self_hosted' => false]);
        $this->invite();

        $this->signInWith(['email_verified' => false])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Acme ID has not verified your email address, so it cannot sign you in. Ask an admin to check the provider.']);

        $this->assertNull(User::firstWhere('email', 'ada@example.com'));
    }

    public function test_on_the_hosted_version_someone_off_the_providers_domains_with_no_invitation_gets_no_account(): void
    {
        config(['app.self_hosted' => false]);
        $this->provider->update(['trust_email' => true]);
        $shared = User::factory()->create(['email' => 'ada@example.com']);
        $shared->organizations()->attach(Organization::factory()->create(), ['role' => 'member']);

        $this->signInWith()->assertRedirect(route('login'))->assertSessionHasErrors(['email' => 'There is no account for this sign-in. Ask an admin to invite you.']);

        $this->assertSame(0, User::query()->managedBy($this->provider->organization_id)->count());
    }

    public function test_on_the_hosted_version_an_issuer_on_an_internal_address_is_never_called(): void
    {
        config(['app.self_hosted' => false]);
        $this->provider->update(['issuer' => 'https://internal.example.com']);

        $this->get(route('oidc.redirect', $this->provider))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => "internal.example.com can't be used for sign-in: it doesn't resolve to a public internet address."]);

        Http::assertNothingSent();
    }

    public function test_on_the_hosted_version_a_token_endpoint_on_an_internal_address_is_never_called(): void
    {
        config(['app.self_hosted' => false]);
        Http::fake([
            'https://id2.example.com/.well-known/openid-configuration' => Http::response([
                'issuer' => 'https://id2.example.com',
                'authorization_endpoint' => 'https://id2.example.com/authorize',
                'token_endpoint' => 'https://internal.example.com/token',
            ]),
        ]);
        $this->app->make(HostResolver::class)->answers['id2.example.com'] = ['93.184.215.15'];
        $this->provider->update(['issuer' => 'https://id2.example.com']);

        $this->signInWith()->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'internal.example.com'));
    }

    public function test_a_self_hosted_install_may_run_its_provider_on_its_own_network(): void
    {
        $this->app->make(HostResolver::class)->answers['id.example.com'] = ['10.0.0.6'];
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $user->organizations()->attach($this->provider->organization_id, ['role' => 'member']);

        $this->signInWith()->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }
}
