<?php
declare(strict_types=1);

namespace Adashe\Http\Middleware;

use Adashe\Infrastructure\Security\Random;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** PRD §1.1: X-Request-Id optional, echoed in response. Only UUIDs are accepted. */
final class RequestIdMiddleware implements MiddlewareInterface
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $id = $request->getHeaderLine('X-Request-Id');
        if (!preg_match(self::UUID, $id)) {
            $id = Random::uuid();
        }
        $response = $handler->handle($request->withAttribute('requestId', $id));
        return $response->withHeader('X-Request-Id', $id);
    }
}
