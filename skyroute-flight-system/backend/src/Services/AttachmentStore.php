<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use SkyRoute\Core\Config;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;

/**
 * Secure attachment storage. Files live outside the web root under random names. The type is detected from the
 * file's leading bytes, not from the filename or the client's claimed type.
 */
final class AttachmentStore
{
    private const SIGNATURES = [
        ['image/jpeg', "\xFF\xD8\xFF", 'jpg'],
        ['image/png', "\x89PNG\r\n\x1a\n", 'png'],
        ['application/pdf', '%PDF-', 'pdf'],
    ];

    public static function directory(): string
    {
        return SKYROUTE_ROOT . '/storage/attachments';
    }

    public static function save(int $ticketId, int $uploaderId, string $filename, string $base64): array
    {
        $raw = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $base64) ?? '', true);
        if ($raw === false || $raw === '') {
            HttpException::validation(['attachment' => 'The file could not be read. Try uploading it again.']);
        }
        $max = (int) Config::get('support.max_attachment_bytes', 2097152);
        if (strlen($raw) > $max) {
            HttpException::validation(['attachment' => 'Attachments must be 2 MB or smaller.']);
        }
        $type = null;
        foreach (self::SIGNATURES as [$mime, $magic, $ext]) {
            if (str_starts_with($raw, $magic)) {
                $type = [$mime, $ext];
                break;
            }
        }
        if ($type === null) {
            HttpException::validation(['attachment' => 'Only JPG, PNG, or PDF files are accepted.']);
        }

        $pdo = Database::connection();
        $count = $pdo->prepare('SELECT COUNT(*) FROM support_attachments WHERE ticket_id = :t');
        $count->execute([':t' => $ticketId]);
        if ((int) $count->fetchColumn() >= (int) Config::get('support.max_attachments_per_ticket', 5)) {
            throw new HttpException(422, 'attachment_limit', 'This request already has the maximum number of attachments.');
        }

        $original = mb_substr(basename(preg_replace('/[^A-Za-z0-9._ -]/', '_', $filename) ?? 'attachment'), 0, 120) ?: 'attachment';
        $stored = bin2hex(random_bytes(16)) . '.' . $type[1];
        $dir = self::directory();
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Attachment storage is not available.');
        }
        if (file_put_contents($dir . '/' . $stored, $raw, LOCK_EX) === false) {
            throw new \RuntimeException('Attachment could not be stored.');
        }
        @chmod($dir . '/' . $stored, 0600);

        $stmt = $pdo->prepare('
            INSERT INTO support_attachments (ticket_id, uploaded_by, original_name, stored_name, mime, size_bytes, sha256)
            VALUES (:t, :u, :name, :stored, :mime, :size, :hash) RETURNING id
        ');
        $stmt->execute([
            ':t' => $ticketId, ':u' => $uploaderId, ':name' => $original, ':stored' => $stored,
            ':mime' => $type[0], ':size' => strlen($raw), ':hash' => hash('sha256', $raw),
        ]);
        return ['id' => (int) $stmt->fetchColumn(), 'name' => $original, 'mime' => $type[0], 'size_bytes' => strlen($raw)];
    }

    /** @return array{path:string, mime:string, name:string} */
    public static function forDownload(int $attachmentId): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM support_attachments WHERE id = :id');
        $stmt->execute([':id' => $attachmentId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'not_found', 'Attachment not found.');
        }
        $path = self::directory() . '/' . basename($row['stored_name']);
        if (!is_file($path)) {
            throw new HttpException(404, 'not_found', 'Attachment not found.');
        }
        return ['path' => $path, 'mime' => $row['mime'], 'name' => $row['original_name'], 'ticket_id' => (int) $row['ticket_id']];
    }
}
