<?php

declare(strict_types=1);

namespace Lyn\Mail;

/**
 * Contract for email delivery transports (SMTP, Resend/Postmark/Mailgun HTTP API, Log, Array).
 */
interface TransportInterface
{
    /** Sends `$message` and returns a provider/RFC message ID. */
    public function send(Message $message): string;
}
