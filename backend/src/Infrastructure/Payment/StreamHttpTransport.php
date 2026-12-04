<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Payment;

use Adashe\Domain\Payment\PaymentProviderException;

/**
 * Production transport: PHP streams over TLS (no ext-curl dependency). Certificates are verified;
 * a short timeout keeps a slow provider from holding the request.
 */
final class StreamHttpTransport implements HttpTransport
{
    public function __construct(private readonly float $timeoutSeconds = 20.0)
    {
    }

    public function request(string $method, string $url, array $headers, ?array $json = null): array
    {
        $lines = ['Accept: application/json'];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $opts = ['method' => $method, 'timeout' => $this->timeoutSeconds, 'ignore_errors' => true, 'header' => ''];
        if ($json !== null) {
            $lines[] = 'Content-Type: application/json';
            $opts['content'] = json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }
        $opts['header'] = implode("\r\n", $lines);
        $ctx = stream_context_create(['http' => $opts, 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);

        $raw = @file_get_contents($url, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        if ($raw === false || $status === 0) {
            throw new PaymentProviderException('Payment provider unreachable: ' . parse_url($url, PHP_URL_HOST));
        }
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            throw new PaymentProviderException("Payment provider returned a non-JSON answer (HTTP $status).");
        }
        return ['status' => $status, 'body' => $body];
    }
}
