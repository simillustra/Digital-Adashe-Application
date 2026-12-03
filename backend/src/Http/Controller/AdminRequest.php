<?php
declare(strict_types=1);

namespace Adashe\Http\Controller;

use Adashe\Application\Admin\AdminContext;
use Adashe\Http\Middleware\RateLimitMiddleware;
use Psr\Http\Message\ServerRequestInterface;

/** Request accessors shared by the admin controllers. */
trait AdminRequest
{
    private function admin(ServerRequestInterface $r): AdminContext
    {
        /** @var AdminContext */
        return $r->getAttribute(AdminContext::ATTRIBUTE);
    }

    /** @return array<string,mixed> */
    private function body(ServerRequestInterface $r): array
    {
        $b = $r->getParsedBody();
        return is_array($b) ? $b : [];
    }

    private function ip(ServerRequestInterface $r): ?string
    {
        return RateLimitMiddleware::clientIp($r);
    }

    private function ua(ServerRequestInterface $r): ?string
    {
        $ua = $r->getHeaderLine('User-Agent');
        return $ua === '' ? null : $ua;
    }

    private function uuid(ServerRequestInterface $r): string
    {
        return (string) $r->getAttribute('uuid');
    }
}
