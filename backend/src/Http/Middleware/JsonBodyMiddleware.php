<?php
declare(strict_types=1);

namespace Adashe\Http\Middleware;

use Adashe\Http\Exception\ApiException;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Parses JSON request bodies. PRD §1.4: malformed JSON -> 400. Bodies must be JSON objects. */
final class JsonBodyMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (in_array($request->getMethod(), ['POST', 'PUT', 'PATCH'], true)) {
            $raw = (string) $request->getBody();
            $parsed = [];
            if (trim($raw) !== '') {
                try {
                    $parsed = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw ApiException::malformedJson();
                }
                if (!is_array($parsed) || ($parsed !== [] && array_is_list($parsed))) {
                    throw ApiException::malformedJson();
                }
            }
            $request = $request->withParsedBody($parsed);
        }
        return $handler->handle($request);
    }
}
