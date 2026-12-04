<?php
declare(strict_types=1);

namespace Adashe\Domain\Payment;

use DateTimeImmutable;

/**
 * The provider's answer about one payment (Payments PRD §2.1 verify() / handleWebhook()).
 * SUCCESS only when the provider says the money was collected. Amount is what the provider collected,
 * as a DECIMAL string, so the service can refuse an amount or currency that does not match the intent.
 */
final class PaymentResult
{
    public const SUCCESS = 'SUCCESS';
    public const FAILED = 'FAILED';
    public const PENDING = 'PENDING';

    public function __construct(
        public readonly string $status,
        public readonly string $providerReference,
        public readonly ?string $amount = null,
        public readonly ?string $currency = null,
        public readonly ?DateTimeImmutable $paidAt = null,
        public readonly ?string $channel = null,
        public readonly ?string $message = null,
    ) {
    }

    public function isSuccess(): bool
    {
        return $this->status === self::SUCCESS;
    }
}
