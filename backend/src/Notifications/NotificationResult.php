<?php
declare(strict_types=1);

namespace Adashe\Notifications;

/** Backend API-First PRD §2.3 */
final class NotificationResult
{
    public function __construct(
        public readonly bool $success,
        public readonly string $channel,
        public readonly ?string $providerMessageId = null,
        public readonly ?string $error = null,
    ) {
    }
}
