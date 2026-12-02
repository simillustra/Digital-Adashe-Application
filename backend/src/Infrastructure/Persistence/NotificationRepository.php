<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Persistence;

use PDO;

/**
 * notification rows (API-First PRD §2.10 / §8): QUEUED on dispatch, then SENT or FAILED.
 * Body holds a plain-text summary only, never the rendered email (which may contain a reset token).
 */
final class NotificationRepository
{
    private const CHANNEL_MAP = ['email' => 'EMAIL', 'sms' => 'SMS', 'push' => 'PUSH', 'in_app' => 'IN_APP'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function createQueued(int $personalIdentityId, string $channel, string $templateKey, string $recipient, string $title, string $summary): int
    {
        $dbChannel = self::CHANNEL_MAP[$channel] ?? throw new \InvalidArgumentException("Unsupported channel: $channel");
        $this->pdo->prepare(
            "INSERT INTO notification (PersonalIdentityId, Channel, TemplateKey, Recipient, Title, Body, Status)
             VALUES (?, ?, ?, ?, ?, ?, 'QUEUED')"
        )->execute([$personalIdentityId, $dbChannel, $templateKey, mb_substr($recipient, 0, 150), mb_substr($title, 0, 150), $summary]);
        return (int) $this->pdo->lastInsertId();
    }

    public function markResult(int $id, bool $success, ?string $providerMessageId, ?string $error, string $now): void
    {
        $this->pdo->prepare(
            'UPDATE notification
                SET Status = ?, Attempts = Attempts + 1, ProviderMessageId = ?, ErrorMessage = ?, SentAt = ?
              WHERE Id = ?'
        )->execute([
            $success ? 'SENT' : 'FAILED',
            $providerMessageId,
            $error === null ? null : mb_substr($error, 0, 255),
            $success ? $now : null,
            $id,
        ]);
    }
}
