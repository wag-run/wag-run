<?php

namespace App\Credentials;

use App\Models\Credential;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;

/**
 * An authentication type the Send email node can send through, such as a
 * connected Google account sending with Gmail.
 *
 * The transport throws a {@see TransportExceptionInterface}
 * for a failure worth retrying, such as the service being down, and any
 * other {@see \RuntimeException} for one that isn't, such as an account
 * that isn't allowed to send. Its message is shown on the failed step.
 */
interface MailSender
{
    /**
     * Where mail sent as $credential goes out.
     */
    public function mailTransport(Credential $credential): TransportInterface;

    /**
     * The address mail sent as $credential comes from, or null to use the
     * install's.
     */
    public function mailFrom(Credential $credential): ?Address;
}
