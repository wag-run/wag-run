<?php

namespace Tests\Feature\Auth;

use App\Models\OidcDomain;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmailFirstSignInTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
    }

    public function test_the_first_step_asks_only_for_the_email(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('email', null));
    }

    public function test_the_email_is_kept_in_the_session_not_the_url(): void
    {
        $this->post(route('login.email'), ['email' => ' Ada@Example.COM '])
            ->assertRedirect(route('login'))
            ->assertSessionHas('login.email', 'ada@example.com');

        $this->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page->component('auth/login')
                ->where('email', 'ada@example.com')
                ->where('passwordAllowed', true)
                ->where('urls.forgetEmail', route('login.email.destroy')));
    }

    public function test_the_email_must_look_like_one(): void
    {
        $this->post(route('login.email'), ['email' => 'not an email'])->assertSessionHasErrors('email');

        $this->assertNull(session('login.email'));
    }

    public function test_an_email_with_an_account_and_one_without_see_the_same_ways_in_on_a_claimed_domain(): void
    {
        User::factory()->orgMember()->create(['email' => 'ada@example.com']);
        $provider = OidcProvider::factory()->for($this->organization)->create(['name' => 'Acme ID']);
        OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'example.com']);

        $known = $this->withSession(['login.email' => 'ada@example.com'])->get(route('login'))->viewData('page')['props'];
        $unknown = $this->withSession(['login.email' => 'bob@example.com'])->get(route('login'))->viewData('page')['props'];

        $this->assertSame('bob@example.com', $unknown['email']);
        $this->assertEquals([...$known, 'email' => null], [...$unknown, 'email' => null]);
    }

    public function test_the_provider_claiming_the_email_comes_first_and_providers_for_other_domains_are_hidden(): void
    {
        $okta = OidcProvider::factory()->for($this->organization)->create(['name' => 'Okta']);
        $entra = OidcProvider::factory()->for($this->organization)->create(['name' => 'Entra ID']);
        $contractors = OidcProvider::factory()->for($this->organization)->create(['name' => 'Contractors']);
        OidcDomain::factory()->for($okta, 'provider')->create(['domain' => 'acme.com']);
        OidcDomain::factory()->for($contractors, 'provider')->create(['domain' => 'contractors.example']);

        $this->assertSame(['okta', 'entra-id'], $this->providers($this->withSession(['login.email' => 'ada@acme.com'])->get(route('login'))));

        User::factory()->orgMember()->create(['email' => 'ada@elsewhere.example']);

        $this->assertSame(['entra-id'], $this->providers($this->withSession(['login.email' => 'ada@elsewhere.example'])->get(route('login'))));
    }

    public function test_an_unknown_email_on_no_claimed_domain_gets_only_the_password(): void
    {
        OidcProvider::factory()->for($this->organization)->create(['name' => 'Acme ID']);

        $response = $this->withSession(['login.email' => 'nobody@elsewhere.example'])->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page->where('passwordAllowed', true));

        $this->assertSame([], $this->providers($response));
    }

    public function test_an_email_deactivated_everywhere_gets_the_same_as_an_unknown_one(): void
    {
        OidcProvider::factory()->for($this->organization)->create(['name' => 'Acme ID']);
        User::factory()->deactivated()->create(['email' => 'gone@elsewhere.example']);

        $this->assertSame([], $this->providers($this->withSession(['login.email' => 'gone@elsewhere.example'])->get(route('login'))));
    }

    public function test_an_account_wins_over_a_domain_another_organization_claims(): void
    {
        $other = Organization::factory()->create();
        $claiming = OidcProvider::factory()->for($other)->create(['name' => 'Other SSO']);
        OidcDomain::factory()->for($claiming, 'provider')->create(['domain' => 'acme.com']);
        OidcProvider::factory()->for($this->organization)->create(['name' => 'Acme ID']);
        User::factory()->orgMember()->create(['email' => 'ada@acme.com']);

        $this->assertSame(['acme-id'], $this->providers($this->withSession(['login.email' => 'ada@acme.com'])->get(route('login'))));
        $this->assertSame(['other-sso'], $this->providers($this->withSession(['login.email' => 'bob@acme.com'])->get(route('login'))));
    }

    public function test_not_you_goes_back_to_the_email_step(): void
    {
        $this->withSession(['login.email' => 'ada@example.com'])
            ->delete(route('login.email.destroy'))
            ->assertRedirect(route('login'))
            ->assertSessionMissing('login.email');

        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('email', null));
    }

    public function test_a_wrong_password_is_reported_on_the_method_step(): void
    {
        $user = User::factory()->orgMember()->create(['email' => 'ada@example.com']);

        $this->withSession(['login.email' => $user->email])
            ->from(route('login'))
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertRedirect(route('login'));

        $this->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page->component('auth/login')
                ->where('email', 'ada@example.com')
                ->where('errors.email', __('auth.failed')));
        $this->assertGuest();
    }

    public function test_the_email_step_is_throttled(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->post(route('login.email'), ['email' => 'ada@example.com'])->assertSessionHasNoErrors();
        }

        $this->post(route('login.email'), ['email' => 'ada@example.com'])->assertSessionHasErrors('email');
    }

    /**
     * The sign-in providers the page offers, in order, by their data-test slug.
     *
     * @return list<string>
     */
    private function providers(TestResponse $response): array
    {
        return collect($response->viewData('page')['props']['providers'])->pluck('slug')->all();
    }
}
