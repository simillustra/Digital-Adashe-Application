<?php
declare(strict_types=1);

namespace Adashe\Tests\Unit\Payment;

use Adashe\Application\Payment\PayInAdapterInterface;
use Adashe\Domain\Payment\InvalidWebhookSignature;
use Adashe\Domain\Payment\Money;
use Adashe\Domain\Payment\PaymentIntent;
use Adashe\Domain\Payment\PaymentResult;
use Adashe\Infrastructure\Clock\FrozenClock;
use Adashe\Infrastructure\Payment\FlutterwavePayInAdapter;
use Adashe\Infrastructure\Payment\PaystackPayInAdapter;
use Adashe\Infrastructure\Payment\SimulatedPayInTransport;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/** Phase 3B — adapter contract, provider signatures and exact money arithmetic (no DB, no network). */
final class PayInAdaptersTest extends TestCase
{
    private const SECRET = 'sk_test_unit_only_abcdef0123456789';

    public function testMoneyIsExactToTheKobo(): void
    {
        $this->assertSame('75.00', Money::percentOf('5000.00', '1.5'));
        $this->assertSame('62.50', Money::percentOf('5000.00', '1.25'));
        $this->assertSame('16.65', Money::percentOf('5000.00', '0.333'));    // 16.65 exactly
        $this->assertSame('0.03', Money::percentOf('5.00', '0.5'));          // 0.025 → half-up → 0.03
        $this->assertSame('5125.00', Money::add('5000.00', '50', '75.00'));
        $this->assertSame(507550, Money::toMinor('5075.5'));
        $this->assertSame('5075.50', Money::fromMinor(507550));
    }

    public function testBothAdaptersImplementThePrdInterfaceWithCardAndBankTransfer(): void
    {
        $sim = new SimulatedPayInTransport(new FrozenClock());
        foreach ([new PaystackPayInAdapter(self::SECRET, $sim), new FlutterwavePayInAdapter('FLWSECK_TEST-x', 'hash', $sim)] as $a) {
            $this->assertInstanceOf(PayInAdapterInterface::class, $a);
            $this->assertContains('card', $a->supportsMethods());
            $this->assertContains('bank_transfer', $a->supportsMethods());
        }
        $this->assertSame(['card', 'bank_transfer', 'ussd'], (new PaystackPayInAdapter(self::SECRET, $sim))->supportsMethods());
    }

    public function testPaystackInitiateAndVerifyMapTheProviderAnswer(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2026-12-04T12:00:00Z'));
        $sim = new SimulatedPayInTransport($clock);
        $a = new PaystackPayInAdapter(self::SECRET, $sim);
        $session = $a->initiate($this->intent('DA-REF1', '5075.00'));
        $this->assertSame('DA-REF1', $session->providerReference);
        $this->assertNotEmpty($session->checkoutUrl);
        $this->assertSame(507500, $sim->calls[0]['json']['amount']);
        $this->assertSame(PaymentResult::PENDING, $a->verify('DA-REF1')->status);
        $sim->settle('DA-REF1');
        $r = $a->verify('DA-REF1');
        $this->assertSame([PaymentResult::SUCCESS, '5075.00', 'NGN'], [$r->status, $r->amount, $r->currency]);
        $this->assertEquals($clock->now(), $r->paidAt);
        $this->assertSame(PaymentResult::PENDING, $a->verify('DA-UNKNOWN')->status, 'unknown reference is not a success');
    }

    public function testPaystackWebhookNeedsTheHmacSha512OfTheRawBody(): void
    {
        $a = new PaystackPayInAdapter(self::SECRET, new SimulatedPayInTransport(new FrozenClock()));
        $raw = '{"event":"charge.success","data":{"reference":"DA-REF2","status":"success","amount":500000,"currency":"NGN"}}';
        $payload = json_decode($raw, true);
        $ok = $a->handleWebhook($payload, ['X-Paystack-Signature' => [hash_hmac('sha512', $raw, self::SECRET)]], $raw);
        $this->assertSame([PaymentResult::SUCCESS, 'DA-REF2', '5000.00'], [$ok->result->status, $ok->result->providerReference, $ok->result->amount]);

        foreach ([[], ['x-paystack-signature' => [hash_hmac('sha512', $raw, 'wrong')]], ['x-paystack-signature' => [hash('sha512', $raw)]]] as $headers) {
            try {
                $a->handleWebhook($payload, $headers, $raw);
                $this->fail('accepted a bad signature');
            } catch (InvalidWebhookSignature) {
                $this->addToAssertionCount(1);
            }
        }
        $other = '{"event":"subscription.create","data":{}}';
        $this->assertNull($a->handleWebhook(json_decode($other, true), ['x-paystack-signature' => [hash_hmac('sha512', $other, self::SECRET)]], $other)->result);
    }

    public function testFlutterwaveWebhookAcceptsTheSecretHashButTrustsOnlyTheApi(): void
    {
        $sim = new SimulatedPayInTransport(new FrozenClock());
        $a = new FlutterwavePayInAdapter('FLWSECK_TEST-x', 'my-hash', $sim);
        $a->initiate($this->intent('DA-FLW1', '5000.00'));
        $raw = '{"event":"charge.completed","data":{"tx_ref":"DA-FLW1","status":"successful","amount":5000}}';
        $this->assertSame(PaymentResult::PENDING, $a->handleWebhook(json_decode($raw, true), ['verif-hash' => ['my-hash']], $raw)->result->status,
            'body says successful, API says pending → pending');
        $sim->settle('DA-FLW1');
        $this->assertSame(PaymentResult::SUCCESS, $a->handleWebhook(json_decode($raw, true),
            ['flutterwave-signature' => [base64_encode(hash_hmac('sha256', $raw, 'my-hash', true))]], $raw)->result->status);
        $this->expectException(InvalidWebhookSignature::class);
        $a->handleWebhook(json_decode($raw, true), ['verif-hash' => ['not-my-hash']], $raw);
    }

    private function intent(string $ref, string $total): PaymentIntent
    {
        return new PaymentIntent('00000000-0000-4000-8000-000000000001', $ref, 'CONTRIBUTION', 'card', '5000.00',
            Money::fromMinor(Money::toMinor($total) - 500000), $total, 'NGN', 'member@example.com', '+2348012345678',
            'Adaobi Okonkwo', new DateTimeImmutable('+30 minutes'));
    }
}
