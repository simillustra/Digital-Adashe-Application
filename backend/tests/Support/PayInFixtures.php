<?php
declare(strict_types=1);

namespace Adashe\Tests\Support;

use Adashe\Infrastructure\Payment\SimulatedPayInTransport;

/**
 * Phase 3B test helpers: the Paystack / Flutterwave sandboxes are replaced by SimulatedPayInTransport (no network,
 * no real keys). The secrets below are test-only values that exist only in this file and the test config.
 */
trait PayInFixtures
{
    protected SimulatedPayInTransport $sim;

    protected const PAYSTACK_TEST_SECRET = 'sk_test_phpunit_only_0123456789abcdef';
    protected const FLW_TEST_SECRET = 'FLWSECK_TEST-phpunit-only-0123456789abcdef-X';
    protected const FLW_TEST_HASH = 'phpunit-flutterwave-secret-hash';

    /** @return array<string,string> */
    protected static function payInConfig(string $gate = 'PAYMENT_INTENT'): array
    {
        return ['PAYMENT_GATE' => $gate, 'PAYSTACK_SECRET_KEY' => self::PAYSTACK_TEST_SECRET,
            'FLUTTERWAVE_SECRET_KEY' => self::FLW_TEST_SECRET, 'FLUTTERWAVE_SECRET_HASH' => self::FLW_TEST_HASH,
            'PAYIN_CALLBACK_URL' => 'http://localhost:4300/payments/return'];
    }

    protected function bootPayIn(?\Adashe\Infrastructure\RateLimit\RateLimiterInterface $limiter = null, string $gate = 'PAYMENT_INTENT'): void
    {
        $this->sim = new SimulatedPayInTransport($this->clock);
        $this->boot($limiter, 'sync', self::payInConfig($gate), null, $this->sim);
    }

    /** @return array<string,mixed> the initiate response data */
    protected function initiatePayIn(string $token, string $provider = 'paystack', array $extra = [], ?string $key = null): array
    {
        $r = $this->call('POST', '/api/v1/payments/contribution/initiate',
            ['Provider' => $provider, 'IdempotencyKey' => $key ?? self::newKey()] + $extra, self::bearer($token));
        $this->assertSame(201, $r['status'], json_encode($r['json']) . $this->serverLog());
        return $r['json']['data'];
    }

    /** A Paystack charge.success webhook body (raw JSON) for this intent. */
    protected static function paystackChargeSuccess(array $intent, ?string $amount = null, ?string $paidAt = null): string
    {
        return json_encode(['event' => 'charge.success', 'data' => [
            'id' => random_int(1000000, 9999999), 'status' => 'success', 'reference' => $intent['ProviderReference'],
            'amount' => (int) round((float) ($amount ?? $intent['TotalAmount']) * 100), 'currency' => 'NGN',
            'paid_at' => $paidAt ?? gmdate('Y-m-d\TH:i:s.000\Z'), 'channel' => 'card', 'gateway_response' => 'Successful',
        ]], JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string,string> */
    protected static function paystackSignature(string $raw, string $secret = self::PAYSTACK_TEST_SECRET): array
    {
        return ['x-paystack-signature' => hash_hmac('sha512', $raw, $secret)];
    }

    /** POST a raw webhook body. */
    protected function postWebhook(string $provider, string $raw, array $headers, string $ip = '52.31.139.75'): array
    {
        return $this->call('POST', "/api/v1/webhooks/payin/$provider", $raw, $headers, $ip);
    }
}
