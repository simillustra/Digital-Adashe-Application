<?php
declare(strict_types=1);

namespace Adashe\Application\Payment;

use Adashe\Domain\Payment\InvalidWebhookSignature;
use Adashe\Domain\Payment\PaymentIntent;
use Adashe\Domain\Payment\PaymentProviderException;
use Adashe\Domain\Payment\PaymentResult;
use Adashe\Domain\Payment\PaymentSession;
use Adashe\Domain\Payment\WebhookOutcome;

/**
 * Payments PRD §2.1 — member-initiated payments into the cooperative. Same openness as
 * NotificationAdapterInterface: a new provider is a new class registered in PayInAdapterRegistry;
 * no domain code changes.
 *
 *   interface PayInAdapterInterface {
 *     getName(): string;                    // 'paystack' | 'flutterwave' | ...
 *     initiate(PaymentIntent $intent): PaymentSession;
 *     verify(string $providerReference): PaymentResult;
 *     handleWebhook(array $payload, array $headers): WebhookOutcome;
 *     supportsMethods(): array;             // ['card','bank_transfer','ussd']
 *   }
 *
 * handleWebhook() takes one extra, optional argument: the raw request body. Provider signatures
 * (Paystack HMAC-SHA512, Flutterwave HMAC-SHA256) are computed over the exact bytes received;
 * re-encoding the parsed array would not reproduce them.
 */
interface PayInAdapterInterface
{
    public function getName(): string;

    /** @throws PaymentProviderException */
    public function initiate(PaymentIntent $intent): PaymentSession;

    /** @throws PaymentProviderException */
    public function verify(string $providerReference): PaymentResult;

    /**
     * @param array<string,mixed>         $payload parsed JSON body
     * @param array<string,list<string>>  $headers request headers (names case-insensitive)
     * @throws InvalidWebhookSignature    when the signature is missing or wrong
     * @throws PaymentProviderException
     */
    public function handleWebhook(array $payload, array $headers, string $rawBody = ''): WebhookOutcome;

    /** @return list<string> subset of card, bank_transfer, ussd */
    public function supportsMethods(): array;
}
