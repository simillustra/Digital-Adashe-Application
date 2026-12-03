<?php
declare(strict_types=1);

namespace Adashe\Notifications;

use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\NotificationRepository;
use Adashe\Infrastructure\Queue\QueueInterface;
use Psr\Clock\ClockInterface;

/**
 * Application entry point for notifications (API-First PRD §8):
 *   1. insert notification row Status=QUEUED
 *   2. push SendNotificationJob
 *   3. the job sends via NotificationService and marks the row SENT / FAILED
 */
final class Notifier
{
    public function __construct(
        private readonly NotificationRepository $repository,
        private readonly QueueInterface $queue,
        private readonly NotificationService $service,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @param string $summary plain-text, secret-free description stored in notification.Body */
    public function queue(int $personalIdentityId, NotificationMessage $message, string $summary): int
    {
        $id = $this->repository->createQueued(
            $personalIdentityId,
            $message->channel,
            $message->templateKey,
            $message->to,
            $message->subject ?? 'Digital Adashe Notification',
            $summary,
        );
        $this->queue->push(new SendNotificationJob($id, $message));
        return $id;
    }

    /**
     * Queue a message to a staff recipient (e.g. security.alert). notification.PersonalIdentityId is NOT NULL in
     * the schema, so there is no notification row; callers audit the send instead.
     */
    public function queueToStaff(NotificationMessage $message): void
    {
        $this->queue->push(new SendNotificationJob(null, $message));
    }

    /** Worker side: execute one job. */
    public function handle(SendNotificationJob $job): NotificationResult
    {
        $result = $this->service->send($job->message);
        if ($job->notificationId !== null) {
            $this->repository->markResult($job->notificationId, $result->success, $result->providerMessageId,
                $result->error, DbTime::format($this->clock->now()));
        }
        return $result;
    }
}
