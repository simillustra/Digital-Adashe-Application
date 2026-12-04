<?php
declare(strict_types=1);

namespace Adashe\Http\Middleware;

use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\RateLimit\RateLimiterInterface;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PRD REQ-SEC-03: auth endpoints 10 req/min per IP; general API 120 req/min per user.
 * $keys returns one or more identities to count against (e.g. IP, and also the
 * phone number for login). Any exhausted bucket -> 429 RATE_LIMITED + Retry-After.
 */
final class RateLimitMiddleware implements MiddlewareInterface
{
    /** @param Closure(ServerRequestInterface):list<string> $keys */
    public function __construct(
        private readonly RateLimiterInterface $limiter,
        private readonly string $scope,
        private readonly int $limit,
        private readonly int $windowSeconds,
        private readonly Closure $keys,
    ) {
    }

    public static function clientIp(ServerRequestInterface $request): string
    {
        // Resolved by ClientIpMiddleware (TRUSTED_PROXIES); otherwise REMOTE_ADDR — X-Forwarded-For is client-controlled.
        $resolved = $request->getAttribute(ClientIpMiddleware::ATTRIBUTE);
        return is_string($resolved) && $resolved !== '' ? $resolved : (string) ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown');
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        foreach (($this->keys)($request) as $key) {
            $result = $this->limiter->hit($this->scope . '|' . $key, $this->limit, $this->windowSeconds);
            if (!$result->allowed) {
                throw ApiException::rateLimited($result->retryAfterSeconds);
            }
        }
        return $handler->handle($request);
    }
}
