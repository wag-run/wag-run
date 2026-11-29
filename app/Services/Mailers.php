<?php

namespace App\Services;

use App\Models\Organization;
use Illuminate\Support\Facades\Mail;

/**
 * Turns SMTP settings saved in the app, the organization's or a workspace
 * authentication setting's, into Laravel mailers. Without organization SMTP
 * settings, mail goes through the server's own mail configuration.
 */
class Mailers
{
    public const ORGANIZATION = 'organization';

    public const ENCRYPTIONS = ['tls', 'ssl', 'none'];

    /**
     * The mailer an organization's emails, and its Send email nodes without
     * their own SMTP server, go through. Without the organization, or without
     * its SMTP settings, the server's own mail configuration.
     */
    public function forOrganization(?Organization $organization): string
    {
        $smtp = $organization?->mail;

        return $smtp ? $this->register(self::ORGANIZATION, $smtp) : (string) config('mail.default');
    }

    /**
     * The mailer for emails about the account itself: invitations, password
     * resets, and email confirmations. Their links prove that the person
     * reads the inbox, so on the hosted version they go through the server's
     * own mail configuration. An organization admin could otherwise read
     * them on an SMTP server they run, and take over the account. On a
     * self-hosted install the organization's settings are the install's own,
     * so they're used as for any other email.
     */
    public function forAccount(?Organization $organization): string
    {
        return config('app.self_hosted') ? $this->forOrganization($organization) : (string) config('mail.default');
    }

    /**
     * Register (or refresh) an SMTP mailer named $name.
     *
     * @param  array<string, mixed>  $smtp  host, port, encryption, username, password, from_address, from_name
     */
    public function register(string $name, array $smtp): string
    {
        config(["mail.mailers.{$name}" => [
            'transport' => 'smtp',
            'scheme' => ($smtp['encryption'] ?? 'tls') === 'ssl' ? 'smtps' : 'smtp',
            'host' => (string) ($smtp['host'] ?? ''),
            'port' => (int) ($smtp['port'] ?? 587),
            'username' => filled($smtp['username'] ?? null) ? (string) $smtp['username'] : null,
            'password' => filled($smtp['password'] ?? null) ? (string) $smtp['password'] : null,
            'auto_tls' => ($smtp['encryption'] ?? 'tls') !== 'none',
            'require_tls' => ($smtp['encryption'] ?? 'tls') === 'tls',
            'timeout' => 30,
            'from' => [
                'address' => (string) ($smtp['from_address'] ?? config('mail.from.address')),
                'name' => filled($smtp['from_name'] ?? null) ? (string) $smtp['from_name'] : config('mail.from.name'),
            ],
        ]]);

        Mail::purge($name);

        return $name;
    }
}
