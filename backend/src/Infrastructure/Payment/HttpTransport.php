<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Payment;

use Adashe\Domain\Payment\PaymentProviderException;

/** Minimal outbound HTTP used by the pay-in adapters, so tests and local runs can swap the network out. */
interface HttpTransport
{
    /**
     * @param array<string,string> $headers
     * @param array<string,mixed>|null $json body, JSON-encoded when given
     * @return array{status:int,body:array<string,mixed>}
     * @throws PaymentProviderException on network failure or a non-JSON answer
     */
    public function request(string $method, string $url, array $headers, ?array $json = null): array;
}
