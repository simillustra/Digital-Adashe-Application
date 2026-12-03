<?php
declare(strict_types=1);

namespace Adashe\Notifications;

use Adashe\Infrastructure\Queue\JobInterface;

/** API-First PRD §5.1 — calls NotificationService->send() for one message and records the outcome. */
final class SendNotificationJob implements JobInterface
{
    public function __construct(
        public readonly ?int $notificationId,   // null: staff recipient, no notification row (schema needs a member)
        public readonly NotificationMessage $message,
    ) {
    }
}
