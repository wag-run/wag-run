<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Services\ApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Passport\ClientRepository;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        Features::twoFactorAuthentication([
            'confirm' => true,
        ]);
    }

    public function test_security_settings_page_can_be_rendered(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->get(route('security.edit'));

        $response->assertOk();

        $response->assertSee('Two-factor authentication');
        $response->assertSee('Enable 2FA');
    }

    public function test_security_settings_page_opens_without_password_confirmation(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('security.edit'))
            ->assertOk();
    }

    public function test_security_settings_page_renders_without_two_factor_when_feature_is_disabled(): void
    {
        config(['fortify.features' => []]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('settings/security')->where('canManageTwoFactor', false));
    }

    public function test_two_factor_authentication_disabled_when_confirmation_abandoned_between_requests(): void
    {
        $user = User::factory()->create();

        $user->forceFill([
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code1', 'code2'])),
            'two_factor_confirmed_at' => null,
        ])->save();

        $this->actingAs($user);

        $this->get(route('security.edit'))->assertInertia(fn (Assert $page) => $page->where('twoFactorEnabled', false));

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
        ]);
    }

    public function test_two_factor_setup_does_not_reveal_the_secret_when_already_enabled(): void
    {
        $user = User::factory()->create();

        $user->forceFill([
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code1', 'code2'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($user);

        $this->postJson(route('settings.two-factor.enable'))
            ->assertOk()
            ->assertExactJson(['enabled' => true]);

        $this->assertSame('test-secret', decrypt($user->refresh()->two_factor_secret));
    }

    public function test_recovery_codes_are_only_loaded_when_requested(): void
    {
        $user = User::factory()->create();

        $user->forceFill([
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code1', 'code2'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($user);

        $this->get(route('security.edit'))->assertInertia(fn (Assert $page) => $page->missing('recoveryCodes'));

        $this->getJson(route('settings.two-factor.recovery-codes'))->assertOk()->assertExactJson(['codes' => ['code1', 'code2']]);
    }

    public function test_password_can_be_updated(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('password'),
        ]);

        $this->actingAs($user);

        $this->put(route('security.password'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    public function test_changing_the_password_keeps_this_browser_and_revokes_tokens_and_apps(): void
    {
        $user = User::factory()->create();
        app(ClientRepository::class)->createPersonalAccessGrantClient(ApiTokens::PERSONAL_ACCESS_CLIENT, 'users');
        $token = $user->createToken('Deploy script')->getToken();

        $this->actingAs($user)->get(route('security.edit'))->assertOk();

        $this->put(route('security.password'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors();

        $this->get(route('security.edit'))->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($token->refresh()->revoked);
    }

    public function test_a_browser_signed_in_before_the_password_changed_elsewhere_is_signed_out(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('security.edit'))->assertOk();

        $user->forceFill(['password' => 'changed-elsewhere'])->save();

        $this->get(route('security.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_correct_password_must_be_provided_to_update_password(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('password'),
        ]);

        $this->actingAs($user);

        $this->put(route('security.password'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasErrors('current_password');
    }

    public function test_two_factor_is_set_up_by_scanning_the_code_and_confirming_it(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $setup = $this->postJson(route('settings.two-factor.enable'))->assertOk()->assertJsonPath('enabled', false)->json();
        $this->assertStringContainsString('<svg', $setup['qrCodeSvg']);

        $this->post(route('settings.two-factor.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertNull($user->refresh()->two_factor_confirmed_at);

        $code = app(Google2FA::class)->getCurrentOtp($setup['manualSetupKey']);
        $this->post(route('settings.two-factor.confirm'), ['code' => $code])->assertSessionHasNoErrors();

        $this->assertTrue($user->refresh()->hasEnabledTwoFactorAuthentication());
    }
}
