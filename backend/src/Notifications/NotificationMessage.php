<?php
declare(strict_types=1);

namespace Adashe\Notifications;

/** Backend API-First PRD §2.2 */
final class NotificationMessage
{
    /**
     * @param array<string,mixed> $templateData
     * @param array<string,mixed> $meta
     */
    public function __construct(
        public readonly string $channel,       // email|sms|whatsapp|push
        public readonly string $to,            // email / phone / device token
        public readonly string $templateKey,   // e.g. auth.welcome
        public readonly array $templateData,   // variables for template
        public readonly ?string $subject = null,   // email only
        public readonly ?string $priority = 'normal',
        public readonly array $meta = [],      // optional tracking ids
    ) {
    }
}
