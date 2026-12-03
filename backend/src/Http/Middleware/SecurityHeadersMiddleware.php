<?php
declare(strict_types=1);

namespace Adashe\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** JSON API hardening headers. Responses carry tokens, so nothing is cached. */
final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store');
        // The dev-only Swagger UI page sets its own (still strict) policy; everything else gets the API one.
        return $response->hasHeader('Content-Security-Policy') ? $response
            : $response->withHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
    }
}
