<?php
declare(strict_types=1);

namespace Adashe\Domain\Payment;

use DateTimeImmutable;

/**
 * What an adapter needs to start a pay-in at the provider (Payments PRD §2.1 initiate(PaymentIntent)).
 * A read-only snapshot of a payment_intent row plus the payer's contact details. Amounts are DECIMAL strings
 * ("5075.00"), never floats.
 */
final class PaymentIntent
{
    public function __construct(
        public readonly string $uuid,
        public readonly string $reference,       // our reference: Paystack `reference`, Flutterwave `tx_ref`
        public readonly string $purpose,         // CONTRIBUTION
        public readonly string $method,          // card | bank_transfer | ussd
        public readonly string $amount,          // base, e.g. "5000.00"
        public readonly string $feeAmount,
        public readonly string $totalAmount,     // what the provider must collect
        public readonly string $currency,        // NGN
        public readonly string $email,
        public readonly string $phone,
        public readonly string $fullName,
        public readonly DateTimeImmutable $expiresAt,
        public readonly ?string $callbackUrl = null,
    ) {
    }

    /** Minor units (kobo) for providers that want integers. */
    public function totalMinorUnits(): int
    {
        return Money::toMinor($this->totalAmount);
    }
}
