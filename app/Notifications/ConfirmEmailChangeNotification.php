<?php

namespace App\Notifications;

use App\Models\User;
use App\Services\Mailers;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * The email sent to the address someone changed their email to, with the link
 * that makes the change. It goes through the email settings of the
 * organization they last worked in ({@see Mailers::forAccount()}).
 */
class ConfirmEmailChangeNotification extends Notification
{
    public const EXPIRES_IN_MINUTES = 60;

    public function __construct(public User $user) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $organization = $this->user->currentOrganization ?? $this->user->organizations()->first();

        return (new MailMessage)
            ->mailer(app(Mailers::class)->forAccount($organization))
            ->subject(__('notifications.confirm_email_change.confirm_your_new_email_address'))
            ->line(__('notifications.confirm_email_change.you_asked_to_change_the', ['app' => config('app.name')]))
            ->action(__('notifications.confirm_email_change.confirm_email_address'), $this->url())
            ->line(__('notifications.confirm_email_change.this_link_expires_in_minutes', ['minutes' => self::EXPIRES_IN_MINUTES]));
    }

    /**
     * A signed link for this account and this address: a later change to
     * another address makes it stop working.
     */
    public function url(): string
    {
        return URL::temporarySignedRoute('profile.email.confirm', now()->addMinutes(self::EXPIRES_IN_MINUTES), [
            'id' => $this->user->getKey(),
            'hash' => sha1((string) $this->user->pending_email),
        ]);
    }
}
