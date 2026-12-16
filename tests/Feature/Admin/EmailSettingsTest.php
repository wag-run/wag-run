<?php

namespace Tests\Feature\Admin;

use App\Mail\WorkflowEmail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmailSettingsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function emailForm(array $overrides = []): array
    {
        return [
            'enabled' => true, 'host' => 'smtp.acme.test', 'port' => '587', 'encryption' => 'tls',
            'username' => 'robot', 'password' => 's3cret-pass', 'fromAddress' => 'robot@acme.test', 'fromName' => 'Acme',
            ...$overrides,
        ];
    }

    public function test_org_admin_saves_smtp_settings_encrypted_and_keeps_the_password_when_left_empty(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->put(route('admin.email.update'), $this->emailForm())->assertSessionHasNoErrors();
        $this->actingAs($admin)->get(route('admin.email'))->assertInertia(fn (Assert $page) => $page
            ->component('admin/email')
            ->where('hasPassword', true)
            ->where('mail.host', 'smtp.acme.test'));
        $this->actingAs($admin)->put(route('admin.email.update'), $this->emailForm(['host' => 'mail.acme.test', 'password' => '']))->assertSessionHasNoErrors();

        $this->assertSame([
            'host' => 'mail.acme.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'robot', 'password' => 's3cret-pass',
            'from_address' => 'robot@acme.test', 'from_name' => 'Acme',
        ], $this->organization()->mail);
        $this->assertStringNotContainsString('s3cret-pass', (string) DB::table('organizations')->value('mail'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'organization.mail_updated']);
    }

    public function test_requires_a_host_and_a_valid_from_address(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)
            ->put(route('admin.email.update'), $this->emailForm(['host' => '', 'fromAddress' => 'not-an-address']))
            ->assertSessionHasErrors([
                'host' => 'The host field is required.',
                'fromAddress' => 'The from address field must be a valid email address.',
            ]);

        $this->assertNull($this->organization()->mail);
    }

    public function test_turning_it_off_clears_the_settings(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $this->organization()->update(['mail' => ['host' => 'smtp.acme.test', 'port' => 587, 'from_address' => 'robot@acme.test']]);

        $this->actingAs($admin)->get(route('admin.email'))
            ->assertInertia(fn (Assert $page) => $page->where('mail.enabled', true));

        $this->actingAs($admin)->put(route('admin.email.update'), ['enabled' => false])->assertSessionHasNoErrors();

        $this->assertNull($this->organization()->mail);
    }

    public function test_send_test_email_goes_to_the_admin_through_the_organization_smtp_server(): void
    {
        Mail::fake();
        $admin = User::factory()->orgAdmin()->create();
        $this->organization()->update(['mail' => ['host' => 'smtp.acme.test', 'port' => 587, 'from_address' => 'robot@acme.test']]);

        $this->actingAs($admin)->post(route('admin.email.test'))->assertInertiaFlash('toast.variant', 'success');

        Mail::assertSent(WorkflowEmail::class, fn (WorkflowEmail $mail) => $mail->hasTo($admin->email) && $mail->mailer === 'organization');
    }
}
