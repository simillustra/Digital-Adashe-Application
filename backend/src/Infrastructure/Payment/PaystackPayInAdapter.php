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
 * Paystack (Payments PRD §2.3: card, bank transfer, USSD; webhook signature verify).
 *
 *   initiate  POST {base}/transaction/initialize   amount in kobo, our reference, channels = [method]
 *   verify    GET  {base}/transaction/verify/{reference}
 *   webhook   header x-paystack-signature = hex HMAC-SHA512 of the RAW body keyed with the secret key;
 *             compared in constant time. Only `charge.success` changes anything.
 *
 * Hosted checkout only (PRD §10 "No card data touches Adashe servers"). The secret key comes from env.
 */
final class PaystackPayInAdapter implements PayInAdapterInterface
{
    private const CHANNELS = ['card' => 'card', 'bank_transfer' => 'bank_transfer', 'ussd' => 'ussd'];

    public function __construct(
        private readonly string $secretKey,
        private readonly HttpTransport $http,
        private readonly string $baseUrl = 'https://api.paystack.co',
    ) {
    }

    public function getName(): string
    {
        return 'paystack';
    }

    public function supportsMethods(): array
    {
        return array_keys(self::CHANNELS);
    }

    public function initiate(PaymentIntent $intent): PaymentSession
    {
        $res = $this->http->request('POST', rtrim($this->baseUrl, '/') . '/transaction/initialize', $this->auth(), array_filter([
            'email' => $intent->email,
            'amount' => $intent->totalMinorUnits(),
            'currency' => $intent->currency,
            'reference' => $intent->reference,
            'channels' => [self::CHANNELS[$intent->method]],
            'callback_url' => $intent->callbackUrl,
            'metadata' => ['PaymentIntentUuid' => $intent->uuid, 'Purpose' => $intent->purpose],
        ], fn($v) => $v !== null));
        $data = $res['body']['data'] ?? null;
        if ($res['status'] >= 300 || ($res['body']['status'] ?? false) !== true || !is_array($data) || empty($data['authorization_url'])) {
            throw new PaymentProviderException('Paystack refused the transaction: ' . self::msg($res));
        }
        return new PaymentSession((string) ($data['reference'] ?? $intent->reference), (string) $data['authorization_url'],
            isset($data['access_code']) ? (string) $data['access_code'] : null);
    }

    public function verify(string $providerReference): PaymentResult
    {
        $res = $this->http->request('GET', rtrim($this->baseUrl, '/') . '/transaction/verify/' . rawurlencode($providerReference), $this->auth());
        $data = $res['body']['data'] ?? null;
        if ($res['status'] === 404 || ($res['status'] < 300 && !is_array($data))) {
            return new PaymentResult(PaymentResult::PENDING, $providerReference, message: 'Transaction not found at Paystack.');
        }
        if ($res['status'] >= 300 || !is_array($data)) {
            throw new PaymentProviderException('Paystack verify failed: ' . self::msg($res));
        }
        return self::result($data, $providerReference);
    }

    public function handleWebhook(array $payload, array $headers, string $rawBody = ''): WebhookOutcome
    {
        $given = strtolower(self::header($headers, 'x-paystack-signature'));
        $raw = $rawBody !== '' ? $rawBody : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($given === '' || !hash_equals(hash_hmac('sha512', (string) $raw, $this->secretKey), $given)) {
            throw new InvalidWebhookSignature('Invalid Paystack signature.');
        }
        $event = (string) ($payload['event'] ?? '');
        $data = $payload['data'] ?? null;
        if ($event !== 'charge.success' || !is_array($data) || empty($data['reference'])) {
            return WebhookOutcome::ignored($event);
        }
        return new WebhookOutcome($event, self::result($data, (string) $data['reference']));
    }

    /** @param array<string,mixed> $data */
    private static function result(array $data, string $reference): PaymentResult
    {
        $status = match (strtolower((string) ($data['status'] ?? ''))) {
            'success' => PaymentResult::SUCCESS,
            'failed', 'reversed', 'abandoned' => PaymentResult::FAILED,
            default => PaymentResult::PENDING,
        };
        $paidAt = null;
        if (!empty($data['paid_at']) || !empty($data['paidAt'])) {
            try {
                $paidAt = new DateTimeImmutable((string) ($data['paid_at'] ?? $data['paidAt']));
            } catch (\Exception) {
                $paidAt = null;
            }
        }
        return new PaymentResult(
            $status,
            (string) ($data['reference'] ?? $reference),
            isset($data['amount']) && is_numeric($data['amount']) ? Money::fromMinor((int) $data['amount']) : null,
            isset($data['currency']) ? strtoupper((string) $data['currency']) : null,
            $paidAt,
            isset($data['channel']) ? (string) $data['channel'] : null,
            isset($data['gateway_response']) ? mb_substr((string) $data['gateway_response'], 0, 200) : null,
        );
    }

    /** @return array<string,string> */
    private function auth(): array
    {
        return ['Authorization' => 'Bearer ' . $this->secretKey];
    }

    /** @param array<string,list<string>|string> $headers */
    public static function header(array $headers, string $name): string
    {
        foreach ($headers as $k => $v) {
            if (strtolower((string) $k) === strtolower($name)) {
                return trim(is_array($v) ? (string) ($v[0] ?? '') : (string) $v);
            }
        }
        return '';
    }

    /** @param array{status:int,body:array<string,mixed>} $res */
    private static function msg(array $res): string
    {
        return 'HTTP ' . $res['status'] . ' ' . mb_substr((string) ($res['body']['message'] ?? ''), 0, 200);
    }
}
