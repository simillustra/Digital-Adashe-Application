<?php
declare(strict_types=1);

namespace Adashe\Notifications;

/** Backend API-First PRD §2.1 — every channel (email, sms, whatsapp, push) implements this. */
interface NotificationAdapterInterface
{
    /** Unique channel key: email | sms | whatsapp | push */
    public function channel(): string;

    /** Whether this adapter is enabled in current environment */
    public function isEnabled(): bool;

    /**
     * Send the message.
     * Must be idempotent where possible.
     * Throw NotificationException on hard failure.
     */
    public function send(NotificationMessage $message): NotificationResult;
}
