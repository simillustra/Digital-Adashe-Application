<?php
declare(strict_types=1);

namespace Adashe\Domain\Payment;

/** Payments PRD §2.1: initiate() "returns checkout URL / access code / transfer reference". */
final class PaymentSession
{
    public function __construct(
        public readonly string $providerReference,
        public readonly ?string $checkoutUrl,
        public readonly ?string $accessCode = null,
    ) {
    }
}
