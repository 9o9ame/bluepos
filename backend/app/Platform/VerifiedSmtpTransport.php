<?php

namespace App\Platform;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/** The probe must actually authenticate over verified TLS, not merely connect. */
final class VerifiedSmtpTransport extends EsmtpTransport
{
    public function start(): void
    {
        parent::start();
        if (! array_key_exists('AUTH', $this->getCapabilities())) {
            $this->stop();
            throw new TransportException('SMTP authentication is not advertised.');
        }
    }
}
