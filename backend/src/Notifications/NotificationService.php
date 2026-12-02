<?php
declare(strict_types=1);

namespace Adashe\Notifications;

/**
 * Backend API-First PRD §2.8 — routes a message to the first enabled adapter for
 * its channel. Adding SMS / WhatsApp / Push = register another adapter; no
 * change here or in calling code.
 */
final class NotificationService
{
    /** @param NotificationAdapterInterface[] $adapters */
    public function __construct(private readonly array $adapters)
    {
    }

    public function send(NotificationMessage $message): NotificationResult
    {
        foreach ($this->adapters as $adapter) {
            if ($adapter->channel() === $message->channel && $adapter->isEnabled()) {
                try {
                    return $adapter->send($message);
                } catch (NotificationException $e) {
                    return new NotificationResult(false, $message->channel, error: $e->getMessage());
                }
            }
        }
        return new NotificationResult(false, $message->channel, error: 'No enabled adapter');
    }

    /**
     * Fan-out to multiple channels (e.g. email + push)
     * @param NotificationMessage[] $messages
     * @return NotificationResult[]
     */
    public function sendMany(array $messages): array
    {
        return array_map(fn(NotificationMessage $m) => $this->send($m), $messages);
    }
}
