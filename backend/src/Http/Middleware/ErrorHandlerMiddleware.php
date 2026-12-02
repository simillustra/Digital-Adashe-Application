<?php
declare(strict_types=1);

namespace Adashe\Http\Middleware;

use Adashe\Http\Exception\ApiException;
use Adashe\Http\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Converts exceptions to the PRD error envelope.
 * Unexpected errors -> 500 INTERNAL_ERROR with no internals in the body;
 * the detail goes to the PHP error log, tagged with the request id.
 */
final class ErrorHandlerMiddleware implements MiddlewareInterface
{
    /** @var \Closure(string):void */
    private \Closure $logger;

    public function __construct(private readonly JsonResponder $responder, ?\Closure $logger = null)
    {
        $this->logger = $logger ?? static fn(string $line) => error_log($line);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (ApiException $e) {
            $response = $this->responder->error($e->status, $e->errorCode, $e->getMessage(), $e->details);
            foreach ($e->headers as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
            return $response;
        } catch (Throwable $e) {
            ($this->logger)(sprintf('[adashe] request=%s %s: %s at %s:%d',
                (string) $request->getAttribute('requestId', '-'), $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
            return $this->responder->error(500, 'INTERNAL_ERROR', 'An unexpected error occurred.');
        }
    }
}
