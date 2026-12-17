<?php

namespace Tests\Feature\Admin;

use App\Models\OidcDomain;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\DomainVerificationNotification;
use App\Support\DnsTxtLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * On the hosted version, a daily check removes a domain's verification once
 * its TXT record has been missing for a week, warning admins first.
 */
class DomainRecheckTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private OidcDomain $domain;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.self_hosted' => false]);
        Notification::fake();
        $this->organization = $this->organization();
        $provider = OidcProvider::factory()->for($this->organization)->create(['name' => 'Okta']);
        $this->domain = OidcDomain::factory()->for($provider, 'provider')->create(['domain' => 'acme.com', 'verified_at' => now()->subMonth()]);
        $this->admin = User::factory()->orgAdmin()->create();
    }

    /**
     * @param  list<string>|null  $records  null for a lookup that fails
     */
    private function dnsAnswers(?array $records): void
    {
        $this->mock(DnsTxtLookup::class, fn (MockInterface $mock) => $mock->shouldReceive('records')->andReturn($records));
    }

    public function test_a_domain_whose_record_is_still_there_is_left_alone(): void
    {
        $this->dnsAnswers([$this->domain->txtRecordValue()]);

        $this->artisan('oidc:check-domains')->assertSuccessful();

        $this->assertNull($this->domain->refresh()->record_missing_since);
        $this->assertTrue($this->domain->isVerified());
        Notification::assertNothingSent();
    }

    public function test_a_missing_record_warns_admins_then_removes_the_verification_after_a_week(): void
    {
        $member = User::factory()->orgMember()->create();
        $this->dnsAnswers(['something-else']);

        $this->artisan('oidc:check-domains')->assertSuccessful();

        $this->assertNotNull($this->domain->refresh()->record_missing_since);
        $this->assertTrue($this->domain->isVerified());
        Notification::assertSentTo($this->admin, DomainVerificationNotification::class, fn ($notification, array $channels) => ! $notification->removed && $channels === ['database', 'mail']);
        Notification::assertNotSentTo($member, DomainVerificationNotification::class);

        $this->travel(6)->days();
        $this->artisan('oidc:check-domains');
        $this->assertTrue($this->domain->refresh()->isVerified());

        $this->travel(1)->days();
        $this->artisan('oidc:check-domains');

        $this->assertFalse($this->domain->refresh()->isVerified());
        $this->assertNull($this->domain->record_missing_since);
        Notification::assertSentTo($this->admin, DomainVerificationNotification::class, fn ($notification) => $notification->removed);
        $this->assertDatabaseHas('audit_logs', ['action' => 'oidc_provider.domain_unverified', 'organization_id' => $this->organization->id]);
    }

    public function test_a_failed_lookup_changes_nothing(): void
    {
        $this->domain->update(['record_missing_since' => now()->subDays(10)]);
        $this->dnsAnswers(null);

        $this->artisan('oidc:check-domains')->assertSuccessful();

        $this->assertTrue($this->domain->refresh()->isVerified());
        $this->assertNotNull($this->domain->record_missing_since);
        Notification::assertNothingSent();
    }

    public function test_a_record_put_back_clears_the_warning(): void
    {
        $this->domain->update(['record_missing_since' => now()->subDays(3)]);
        $this->dnsAnswers([$this->domain->txtRecordValue()]);

        $this->artisan('oidc:check-domains');

        $this->assertNull($this->domain->refresh()->record_missing_since);
        $this->assertTrue($this->domain->isVerified());
    }

    public function test_self_hosted_installs_skip_the_check(): void
    {
        config(['app.self_hosted' => true]);
        $this->mock(DnsTxtLookup::class, fn (MockInterface $mock) => $mock->shouldNotReceive('records'));

        $this->artisan('oidc:check-domains')->assertSuccessful();
    }

    public function test_the_sign_in_providers_page_shows_a_missing_record_and_when_verification_ends(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29));
        $this->domain->update(['record_missing_since' => now()]);

        $this->actingAs($this->admin)->get(route('admin.sign-in-provider', $this->domain->provider))->assertInertia(fn (Assert $page) => $page
            ->where('domains.0.domain', 'acme.com')
            ->where('domains.0.verified', true)
            ->where('domains.0.recordMissingSince', 'Nov 29, 2026')
            ->where('domains.0.verificationRemovedOn', 'Dec 6, 2026'));
    }
}
