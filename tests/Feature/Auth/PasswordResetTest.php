<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use App\Services\ApiTokens;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Passport\ClientRepository;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::resetPasswords());
    }

    public function test_reset_password_link_screen_can_be_rendered(): void
    {
        $response = $this->get(route('password.request'));

        $response->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/forgot-password')->where('urls.email', route('password.email')));
    }

    public function test_reset_password_screen_can_be_rendered(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.request'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPasswordNotification::class, function ($notification) {
            $response = $this->get(route('password.reset', $notification->token));

            $response->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/reset-password')->where('token', $notification->token));

            return true;
        });
    }

    #[TestWith(['new-password', 'different', 'The password field confirmation does not match.'])]
    #[TestWith(['short', 'short', 'The password field must be at least 8 characters.'])]
    public function test_password_is_not_reset_when_the_new_password_fails_validation(string $password, string $confirmation, string $message): void
    {
        $user = User::factory()->create();

        $this->post(route('password.update'), [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => $password,
            'password_confirmation' => $confirmation,
        ])->assertSessionHasErrors(['password' => $message]);

        $this->assertTrue(Hash::check('password', $user->refresh()->password));
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.request'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPasswordNotification::class, function ($notification) use ($user) {
            $response = $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

            $response
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login', absolute: false));

            return true;
        });

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    public function test_a_reset_revokes_the_account_s_tokens_and_counts_its_email_as_verified(): void
    {
        $user = User::factory()->unverified()->create();
        app(ClientRepository::class)->createPersonalAccessGrantClient(ApiTokens::PERSONAL_ACCESS_CLIENT, 'users');
        $token = $user->createToken('Made by someone else')->getToken();

        $this->post(route('password.update'), [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors();

        $this->assertTrue($token->refresh()->revoked);
        $this->assertTrue($user->refresh()->hasVerifiedEmail());
    }

    public function test_a_reset_link_request_gets_the_same_answer_with_or_without_an_account(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $answer = "If that email has an account, we've sent a reset link.";

        $this->post(route('password.request'), ['email' => 'nobody@example.com'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', $answer);

        $this->post(route('password.request'), ['email' => $user->email])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', $answer);

        $this->post(route('password.request'), ['email' => $user->email])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', $answer);

        Notification::assertSentToTimes($user, ResetPasswordNotification::class, 1);
    }

    public function test_the_reset_email_is_queued(): void
    {
        $this->assertInstanceOf(ShouldQueue::class, new ResetPasswordNotification('token'));
    }
}
