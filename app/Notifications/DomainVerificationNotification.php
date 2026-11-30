<?php

namespace App\Notifications;

use App\Models\OidcDomain;
use App\Services\Mailers;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an organization's admins, in the app and by email, that a verified
 * email domain's TXT record has gone missing, or that its verification has
 * been removed because it stayed missing.
 */
class DomainVerificationNotification extends Notification
{
    public function __construct(public OidcDomain $domain, public bool $removed) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $data = $this->toArray($notifiable);

        return (new MailMessage)
            ->mailer(app(Mailers::class)->forOrganization($this->domain->organization))
            ->subject($data['title'])
            ->line($data['body'])
            ->action(__('notifications.domain_verification.open_sign_in_providers'), $data['url']);
    }

    /**
     * @return array{title: string, body: string, url: string, icon: string}
     */
    public function toArray(object $notifiable): array
    {
        $replace = [
            'domain' => $this->domain->domain,
            'record' => $this->domain->txtRecordName(),
            'date' => $this->domain->verificationRemovedOn()?->toFormattedDateString(),
        ];

        return [
            'title' => $this->removed
                ? __('notifications.domain_verification.domain_is_no_longer_verified', $replace)
                : __('notifications.domain_verification.domain_s_dns_record_is_missing', $replace),
            'body' => $this->removed
                ? __('notifications.domain_verification.the_record_stayed_missing_so', $replace)
                : __('notifications.domain_verification.put_the_record_back_by', $replace),
            'url' => route('admin.sign-in-providers'),
            'icon' => 'exclamation-triangle',
        ];
    }
}
