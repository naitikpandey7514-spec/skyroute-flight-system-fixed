<?php
declare(strict_types=1);

namespace SkyRoute\Services;

/**
 * Outbound mail abstraction. Implement a provider class (SES, SendGrid, Postmark, etc.) and bind it here
 * when MAIL_* configuration is available. Until then OutboxMailer records messages without sending them.
 */
interface Mailer
{
    public function send(string $to, string $subject, string $body): void;
}
