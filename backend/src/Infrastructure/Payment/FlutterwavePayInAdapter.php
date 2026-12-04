<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Payment;

use Adashe\Application\Payment\PayInAdapterInterface;
use Adashe\Domain\Payment\InvalidWebhookSignature;
use Adashe\Domain\Payment\Money;
use Adashe\Domain\Payment\PaymentIntent;
use Adashe\Domain\Payment\PaymentProviderException;
use Adashe\Domain\Payment\PaymentResult;
use Adashe\Domain\Payment\PaymentSession;
use Adashe\Domain\Payment\WebhookOutcome;
use DateTimeImmutable;

/**
 * Flutterwave v3 (Payments PRD §2.3: card, transfer; webhook verification).
 *
 *   initiate  POST {base}/payments  tx_ref = our reference, amount in NGN, payment_options = method
 *   verify    GET  {base}/transactions/verify_by_reference?tx_ref={reference}
 *   webhook   the dashboard "secret hash": either header `verif-hash` equal to it (v3), or header
 *             `flutterwave-signature` = base64 HMAC-SHA256 of the raw body keyed with it. Both compared
 *             in constant time. Because a static hash is weaker than an HMAC, the webhook is never trusted
 *             on its own: the transaction is RE-VERIFIED through the API (Flutterwave's own guidance), and
 *             only that answer is returned.
 */
final class FlutterwavePayInAdapter implements PayInAdapterInterface
{
    private const OPTIONS = ['card' => 'card', 'bank_transfer' => 'banktransfer'];

    public function __construct(
        private readonly string $secretKey,
        private readonly string $secretHash,
        private readonly HttpTransport $http,
        private readonly string $baseUrl = 'https://api.flutterwave.com/v3',
    ) {
    }

    public function getName(): string
    {
        return 'flutterwave';
    }

    public function supportsMethods(): array
    {
        return array_keys(self::OPTIONS);
    }

    public function initiate(PaymentIntent $intent): PaymentSession
    {
        $res = $this->http->request('POST', rtrim($this->baseUrl, '/') . '/payments', $this->auth(), array_filter([
            'tx_ref' => $intent->reference,
            'amount' => $intent->totalAmount,
            'currency' => $intent->currency,
            'redirect_url' => $intent->callbackUrl,
            'payment_options' => self::OPTIONS[$intent->method],
            'customer' => ['email' => $intent->email, 'phonenumber' => $intent->phone, 'name' => $intent->fullName],
            'customizations' => ['title' => 'Digital Adashe contribution'],
            'meta' => ['PaymentIntentUuid' => $intent->uuid, 'Purpose' => $intent->purpose],
        ], fn($v) => $v !== null));
        $link = $res['body']['data']['link'] ?? null;
        if ($res['status'] >= 300 || ($res['body']['status'] ?? '') !== 'success' || !is_string($link) || $link === '') {
            throw new PaymentProviderException('Flutterwave refused the payment: HTTP ' . $res['status'] . ' '
                . mb_substr((string) ($res['body']['message'] ?? ''), 0, 200));
        }
        return new PaymentSession($intent->reference, $link);
    }

    public function verify(string $providerReference): PaymentResult
    {
        $res = $this->http->request('GET', rtrim($this->baseUrl, '/') . '/transactions/verify_by_reference?tx_ref='
            . rawurlencode($providerReference), $this->auth());
        $data = $res['body']['data'] ?? null;
        if ($res['status'] === 404 || ($res['status'] === 400 && !is_array($data))) {
            return new PaymentResult(PaymentResult::PENDING, $providerReference, message: 'Transaction not found at Flutterwave.');
        }
        if ($res['status'] >= 300 || !is_array($data)) {
            throw new PaymentProviderException('Flutterwave verify failed: HTTP ' . $res['status']);
        }
        $status = match (strtolower((string) ($data['status'] ?? ''))) {
            'successful' => PaymentResult::SUCCESS,
            'failed', 'cancelled' => PaymentResult::FAILED,
            default => PaymentResult::PENDING,
        };
        $paidAt = null;
        if (!empty($data['created_at'])) {
            try {
                $paidAt = new DateTimeImmutable((string) $data['created_at']);
            } catch (\Exception) {
                $paidAt = null;
            }
        }
        return new PaymentResult($status, (string) ($data['tx_ref'] ?? $providerReference),
            isset($data['amount']) && is_numeric($data['amount']) ? Money::fromMinor(Money::toMinor(sprintf('%.2F', (float) $data['amount']))) : null,
            isset($data['currency']) ? strtoupper((string) $data['currency']) : null,
            $paidAt,
            isset($data['payment_type']) ? (string) $data['payment_type'] : null,
            isset($data['processor_response']) ? mb_substr((string) $data['processor_response'], 0, 200) : null);
    }

    public function handleWebhook(array $payload, array $headers, string $rawBody = ''): WebhookOutcome
    {
        if ($this->secretHash === '') {
            throw new InvalidWebhookSignature('Flutterwave secret hash is not configured.');
        }
        $hmac = PaystackPayInAdapter::header($headers, 'flutterwave-signature');
        $verif = PaystackPayInAdapter::header($headers, 'verif-hash');
        $raw = $rawBody !== '' ? $rawBody : (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ok = ($hmac !== '' && hash_equals(base64_encode(hash_hmac('sha256', $raw, $this->secretHash, true)), $hmac))
            || ($verif !== '' && hash_equals($this->secretHash, $verif));
        if (!$ok) {
            throw new InvalidWebhookSignature('Invalid Flutterwave signature.');
        }
        $event = (string) ($payload['event'] ?? $payload['event.type'] ?? '');
        $ref = $payload['data']['tx_ref'] ?? $payload['txRef'] ?? null;
        if (!in_array($event, ['charge.completed', 'CARD_TRANSACTION', 'BANK_TRANSFER_TRANSACTION'], true) || !is_string($ref) || $ref === '') {
            return WebhookOutcome::ignored($event);
        }
        // Never trust the webhook body: ask Flutterwave for the authoritative status and amount.
        return new WebhookOutcome($event, $this->verify($ref));
    }

    /** @return array<string,string> */
    private function auth(): array
    {
        return ['Authorization' => 'Bearer ' . $this->secretKey];
    }
}
