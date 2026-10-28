<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use SkyRoute\Core\Database;

/** Stores messages in mail_outbox with status "simulated". Nothing is delivered to a real inbox. */
final class OutboxMailer implements Mailer
{
    public function send(string $to, string $subject, string $body): void
    {
        $stmt = Database::connection()->prepare(
            "INSERT INTO mail_outbox (to_address, subject, body, status) VALUES (:to, :subject, :body, 'simulated')"
        );
        $stmt->execute([':to' => $to, ':subject' => $subject, ':body' => $body]);
    }
}
