<?php

namespace App\Http\Controllers\Admin;

use App\Credentials\Types\Smtp;
use App\Mail\WorkflowEmail;
use App\Models\Organization;
use App\Services\Mailers;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Org settings › Email: the organization's own SMTP server, and a test
 * email through it.
 */
class EmailController extends AdminController
{
    public function edit(): Response
    {
        $mail = Organization::current()->mail;

        return $this->render('admin/email', __('admin.email.title'), [
            'subheading' => config('app.self_hosted') ? __('admin.email.the_smtp_server_the_app') : __('admin.email.the_smtp_server_for_notification', ['app' => config('app.name')]),
            'mail' => [
                'enabled' => $mail !== null,
                'host' => (string) ($mail['host'] ?? ''),
                'port' => $mail['port'] ?? 587,
                'encryption' => (string) ($mail['encryption'] ?? 'tls'),
                'username' => (string) ($mail['username'] ?? ''),
                'fromAddress' => (string) ($mail['from_address'] ?? config('mail.from.address')),
                'fromName' => (string) ($mail['from_name'] ?? config('mail.from.name')),
            ],
            'hasPassword' => filled($mail['password'] ?? null),
            'encryptions' => collect(Smtp::encryptionOptions())
                ->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])
                ->values(),
            'updateUrl' => route('admin.email.update'),
            'testUrl' => route('admin.email.test'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorizeAdmin();

        $organization = Organization::current();

        if (! $request->boolean('enabled')) {
            if ($organization->mail !== null) {
                $organization->forceFill(['mail' => null])->save();
                Audit::record('organization.mail_updated', $organization, metadata: ['enabled' => false]);
            }

            return $this->saved();
        }

        $validated = $request->validate([
            'host' => ['required', 'string', 'max:255'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'encryption' => ['required', Rule::in(Mailers::ENCRYPTIONS)],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:1000'],
            'fromAddress' => ['required', 'email', 'max:255'],
            'fromName' => ['nullable', 'string', 'max:255'],
        ]);

        $username = (string) ($validated['username'] ?? '');
        $password = (string) ($validated['password'] ?? '');

        $organization->forceFill(['mail' => [
            'host' => $validated['host'],
            'port' => (int) $validated['port'],
            'encryption' => $validated['encryption'],
            'username' => $username ?: null,
            'password' => $password !== '' ? $password : ($username ? ($organization->mail['password'] ?? null) : null),
            'from_address' => $validated['fromAddress'],
            'from_name' => ($validated['fromName'] ?? '') ?: null,
        ]])->save();

        Audit::record('organization.mail_updated', $organization, metadata: ['enabled' => true, 'host' => $validated['host']]);

        return $this->saved();
    }

    /**
     * Send a test email to the signed-in admin through the saved settings.
     */
    public function test(Mailers $mailers): RedirectResponse
    {
        $this->authorizeAdmin();

        $user = Auth::user();

        try {
            Mail::mailer($mailers->forOrganization(Organization::current()))->to($user->email)->send(new WorkflowEmail(
                __('admin.email.test_email_from_app', ['app' => config('app.name')]),
                __('admin.email.if_you_can_read_this'),
            ));
        } catch (TransportExceptionInterface $exception) {
            Inertia::flash('toast', ['text' => __('admin.email.test_email_failed', ['message' => $exception->getMessage()]), 'variant' => 'danger']);

            return back();
        }

        Inertia::flash('toast', ['text' => __('admin.email.test_email_sent_to', ['email' => $user->email]), 'variant' => 'success']);

        return back();
    }

    private function saved(): RedirectResponse
    {
        Inertia::flash('toast', ['text' => __('admin.email.email_settings_saved'), 'variant' => 'success']);

        return back();
    }
}
