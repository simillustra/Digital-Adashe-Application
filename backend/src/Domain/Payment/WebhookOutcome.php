<?php
declare(strict_types=1);

namespace Adashe\Domain\Payment;

/**
 * Result of PayInAdapterInterface::handleWebhook (Payments PRD §2.1). The signature has already been
 * verified when an outcome is returned (an invalid signature throws InvalidWebhookSignature).
 *  - $result null: an event we do not act on (acknowledged with 200, nothing changes).
 */
final class WebhookOutcome
{
    public function __construct(
        public readonly string $event,
        public readonly ?PaymentResult $result,
    ) {
    }

    public static function ignored(string $event): self
    {
        return new self($event, null);
    }
}
