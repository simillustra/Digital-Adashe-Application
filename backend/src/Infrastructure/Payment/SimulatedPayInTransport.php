<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Payment;

use Adashe\Domain\Payment\Money;
use Psr\Clock\ClockInterface;

/**
 * A stand-in for the Paystack and Flutterwave sandboxes, for tests and local evidence runs only
 * (APP_ENV local/testing + PAYIN_HTTP_SIMULATOR=1; Application refuses it anywhere else and
 * check:production fails on it). It answers the four calls the adapters make:
 *
 *   POST …/transaction/initialize                 (Paystack)    → authorization_url
 *   GET  …/transaction/verify/{reference}          (Paystack)    → status success|failed|ongoing, amount in kobo
 *   POST …/payments                                (Flutterwave) → link
 *   GET  …/transactions/verify_by_reference?tx_ref (Flutterwave) → status successful|failed|pending
 *
 * A transaction starts "pending" (or "success" when $autoApprove); tests move it with settle().
 * State lives in memory, or in a JSON file when $storeFile is set (so `php -S` requests share it).
 * Nothing here touches the network, and no key is needed.
 */
final class SimulatedPayInTransport implements HttpTransport
{
    /** @var array<string,array{provider:string,amountMinor:int,currency:string,status:string,paidAt:?string,amountOverrideMinor:?int}> */
    private array $tx = [];

    /** @var list<array{method:string,url:string,headers:array<string,string>,json:?array<string,mixed>}> */
    public array $calls = [];

    public bool $failNextInitialize = false;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly ?string $storeFile = null,
        private readonly bool $autoApprove = false,
    ) {
    }

    /** Test / evidence hook: what the provider will report for $reference from now on. */
    public function settle(string $reference, string $status = 'success', ?string $paidAt = null, ?string $collectedAmount = null): void
    {
        $this->load();
        if (!isset($this->tx[$reference])) {
            throw new \InvalidArgumentException("Unknown simulated transaction $reference");
        }
        $this->tx[$reference]['status'] = $status;
        $this->tx[$reference]['paidAt'] = $status === 'success' ? ($paidAt ?? $this->clock->now()->format(DATE_ATOM)) : null;
        $this->tx[$reference]['amountOverrideMinor'] = $collectedAmount === null ? null : Money::toMinor($collectedAmount);
        $this->save();
    }

    public function request(string $method, string $url, array $headers, ?array $json = null): array
    {
        $this->calls[] = compact('method', 'url', 'headers', 'json');
        $this->load();
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        if ($method === 'POST' && str_ends_with($path, '/transaction/initialize')) {
            if ($this->failNextInitialize) {
                $this->failNextInitialize = false;
                return ['status' => 503, 'body' => ['status' => false, 'message' => 'Simulated outage']];
            }
            $ref = (string) $json['reference'];
            $this->open($ref, 'paystack', (int) $json['amount'], (string) $json['currency']);
            return ['status' => 200, 'body' => ['status' => true, 'message' => 'Authorization URL created', 'data' => [
                'authorization_url' => 'https://checkout.paystack.test/sim-' . substr(hash('sha256', $ref), 0, 16),
                'access_code' => 'sim_' . substr(hash('sha256', "ac$ref"), 0, 12), 'reference' => $ref]]];
        }
        if ($method === 'GET' && preg_match('#/transaction/verify/([^/]+)$#', $path, $m)) {
            $t = $this->tx[rawurldecode($m[1])] ?? null;
            if ($t === null || $t['provider'] !== 'paystack') {
                return ['status' => 404, 'body' => ['status' => false, 'message' => 'Transaction reference not found']];
            }
            return ['status' => 200, 'body' => ['status' => true, 'message' => 'Verification successful', 'data' => [
                'status' => match ($t['status']) { 'success' => 'success', 'failed' => 'failed', default => 'ongoing' },
                'reference' => rawurldecode($m[1]), 'amount' => $t['amountOverrideMinor'] ?? $t['amountMinor'],
                'currency' => $t['currency'], 'paid_at' => $t['paidAt'], 'channel' => 'card', 'gateway_response' => 'Simulated']]];
        }
        if ($method === 'POST' && str_ends_with($path, '/payments')) {
            $ref = (string) $json['tx_ref'];
            $this->open($ref, 'flutterwave', Money::toMinor((string) $json['amount']), (string) $json['currency']);
            return ['status' => 200, 'body' => ['status' => 'success', 'message' => 'Hosted Link',
                'data' => ['link' => 'https://checkout.flutterwave.test/sim-' . substr(hash('sha256', $ref), 0, 16)]]];
        }
        if ($method === 'GET' && str_ends_with($path, '/transactions/verify_by_reference')) {
            $ref = (string) ($query['tx_ref'] ?? '');
            $t = $this->tx[$ref] ?? null;
            if ($t === null || $t['provider'] !== 'flutterwave') {
                return ['status' => 400, 'body' => ['status' => 'error', 'message' => 'No transaction was found for this id', 'data' => null]];
            }
            return ['status' => 200, 'body' => ['status' => 'success', 'message' => 'Transaction fetched successfully', 'data' => [
                'id' => crc32($ref), 'tx_ref' => $ref,
                'status' => match ($t['status']) { 'success' => 'successful', 'failed' => 'failed', default => 'pending' },
                'amount' => Money::fromMinor($t['amountOverrideMinor'] ?? $t['amountMinor']), 'currency' => $t['currency'],
                'created_at' => $t['paidAt'], 'payment_type' => 'card', 'processor_response' => 'Simulated']]];
        }
        return ['status' => 404, 'body' => ['status' => false, 'message' => "Simulator: no route for $method $path"]];
    }

    private function open(string $ref, string $provider, int $amountMinor, string $currency): void
    {
        $this->tx[$ref] = ['provider' => $provider, 'amountMinor' => $amountMinor, 'currency' => $currency,
            'status' => $this->autoApprove ? 'success' : 'pending',
            'paidAt' => $this->autoApprove ? $this->clock->now()->format(DATE_ATOM) : null, 'amountOverrideMinor' => null];
        $this->save();
    }

    private function load(): void
    {
        if ($this->storeFile !== null && is_file($this->storeFile)) {
            $data = json_decode((string) file_get_contents($this->storeFile), true);
            $this->tx = is_array($data) ? $data : [];
        }
    }

    private function save(): void
    {
        if ($this->storeFile !== null) {
            file_put_contents($this->storeFile, json_encode($this->tx, JSON_PRETTY_PRINT), LOCK_EX);
        }
    }
}
