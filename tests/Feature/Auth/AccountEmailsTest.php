<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Models\Workspace;
use App\Notifications\InvitationNotification;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use App\Notifications\WorkflowNotification;
use App\Services\Invitations;
use App\Services\Mailers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Account emails go through the organization's email settings on a
 * self-hosted install, and through the server's own mail configuration on
 * the hosted version, where an organization admin could read them.
 */
class AccountEmailsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{\Closure(): BaseNotification}>
     */
    public static function accountEmails(): array
    {
        return [
            'email confirmation' => [fn () => new VerifyEmailNotification],
            'password reset' => [fn () => new ResetPasswordNotification('token')],
        ];
    }

    #[DataProvider('accountEmails')]
    public function test_account_emails_go_through_the_organizations_smtp_server_when_it_has_one(\Closure $notification): void
    {
        $user = User::factory()->orgMember()->unverified()->create();

        $this->assertSame(config('mail.default'), $notification()->toMail($user)->mailer);

        $this->organization()->update(['mail' => ['host' => 'smtp.acme.test', 'port' => 587, 'from_address' => 'robot@acme.test']]);

        $this->assertSame(Mailers::ORGANIZATION, $notification()->toMail($user->refresh())->mailer);
    }

    public function test_the_confirmation_email_is_the_apps_own(): void
    {
        Notification::fake();
        $user = User::factory()->orgMember()->unverified()->create();

        $user->sendEmailVerificationNotification();

        Notification::assertSentTo($user, VerifyEmailNotification::class);
    }

    #[DataProvider('accountEmails')]
    public function test_on_the_hosted_version_account_emails_skip_the_organizations_smtp_server(\Closure $notification): void
    {
        config(['app.self_hosted' => false]);
        $user = User::factory()->orgMember()->unverified()->create();
        $this->organization()->update(['mail' => ['host' => 'smtp.acme.test', 'port' => 587, 'from_address' => 'robot@acme.test']]);

        $this->assertSame(config('mail.default'), $notification()->toMail($user->refresh())->mailer);
    }

    public function test_invitations_skip_the_organizations_smtp_server_only_on_the_hosted_version(): void
    {
        Notification::fake();
        $workspace = Workspace::factory()->create();
        $workspace->organization->update(['mail' => ['host' => 'smtp.acme.test', 'port' => 587, 'from_address' => 'robot@acme.test']]);
        [$invitation, $token] = app(Invitations::class)->invite($workspace->organization, 'invitee@example.com', User::factory()->create());
        $mailer = fn () => (new InvitationNotification($invitation, $token))->toMail(new AnonymousNotifiable)->mailer;

        $this->assertSame(Mailers::ORGANIZATION, $mailer());

        config(['app.self_hosted' => false]);

        $this->assertSame(config('mail.default'), $mailer());
    }

    public function test_on_the_hosted_version_workflow_emails_still_use_the_organizations_smtp_server(): void
    {
        config(['app.self_hosted' => false]);
        $workspace = Workspace::factory()->create();
        $workspace->organization->update(['mail' => ['host' => 'smtp.acme.test', 'port' => 587, 'from_address' => 'robot@acme.test']]);
        $user = User::factory()->orgMember()->create();

        $notification = new WorkflowNotification('Title', 'Body', null, $workspace->id, ['mail']);

        $this->assertSame(Mailers::ORGANIZATION, $notification->toMail($user)->mailer);
    }
}
