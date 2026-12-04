<?php
declare(strict_types=1);

namespace Adashe\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Resolves the real client IP once per request (attribute `clientIp`) for rate limiting and audit_log.IpAddress.
 *
 * Default (TRUSTED_PROXIES empty): REMOTE_ADDR only — X-Forwarded-For is client-controlled and ignored.
 * Behind a reverse proxy / load balancer, list its addresses in TRUSTED_PROXIES (IPs or CIDRs, comma-separated).
 * Only when the direct peer is trusted is X-Forwarded-For read, right to left, skipping trusted hops; the first
 * untrusted address is the client. A spoofed left-most entry therefore never wins over what the proxy appended.
 */
final class ClientIpMiddleware implements MiddlewareInterface
{
    public const ATTRIBUTE = 'clientIp';

    /** @var list<array{0:string,1:int}> packed network + prefix length */
    private array $trusted = [];

    public function __construct(string $trustedProxies)
    {
        foreach (array_filter(array_map('trim', explode(',', $trustedProxies))) as $entry) {
            [$ip, $bits] = str_contains($entry, '/') ? explode('/', $entry, 2) : [$entry, null];
            $packed = @inet_pton($ip);
            if ($packed === false) {
                throw new \InvalidArgumentException("TRUSTED_PROXIES: invalid address '$entry'.");
            }
            $max = strlen($packed) * 8;
            $len = $bits === null ? $max : (int) $bits;
            if ($bits !== null && (!ctype_digit($bits) || $len > $max)) {
                throw new \InvalidArgumentException("TRUSTED_PROXIES: invalid prefix in '$entry'.");
            }
            $this->trusted[] = [$packed, $len];
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request->withAttribute(self::ATTRIBUTE, $this->resolve($request)));
    }

    public function resolve(ServerRequestInterface $request): string
    {
        $peer = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown');
        if ($this->trusted === [] || !$this->isTrusted($peer)) {
            return $peer;
        }
        $hops = array_reverse(array_filter(array_map('trim', explode(',', $request->getHeaderLine('X-Forwarded-For')))));
        $client = $peer;
        foreach ($hops as $hop) {
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                break;                                  // malformed chain: keep the last address we could trust
            }
            $client = $hop;
            if (!$this->isTrusted($hop)) {
                break;
            }
        }
        return $client;
    }

    private function isTrusted(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        foreach ($this->trusted as [$net, $len]) {
            if (strlen($net) !== strlen($packed)) {
                continue;
            }
            $bytes = intdiv($len, 8);
            $rest = $len % 8;
            if (substr($packed, 0, $bytes) !== substr($net, 0, $bytes)) {
                continue;
            }
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }
}
