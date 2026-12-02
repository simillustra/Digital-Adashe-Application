<?php
declare(strict_types=1);

namespace Adashe\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Runs PSR-15 middleware in order, then the final handler. */
final class Pipeline implements RequestHandlerInterface
{
    /** @param list<MiddlewareInterface> $middleware */
    public function __construct(private readonly array $middleware, private readonly RequestHandlerInterface $final)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->middleware === []) {
            return $this->final->handle($request);
        }
        $first = $this->middleware[0];
        return $first->process($request, new self(array_slice($this->middleware, 1), $this->final));
    }
}
