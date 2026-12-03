<?php
declare(strict_types=1);

namespace Adashe\Http\Controller;

use Adashe\Application\Auth\AuthContext;
use Adashe\Application\Board\BoardContributionService;
use Adashe\Http\JsonResponder;
use Adashe\Http\Middleware\RateLimitMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Detailed Endpoints PRD §3 (me/board-contributions) and §4 (board-contributions). */
final class BoardContributionController
{
    public function __construct(private readonly BoardContributionService $service, private readonly JsonResponder $responder)
    {
    }

    public function create(ServerRequestInterface $r): ResponseInterface
    {
        $body = $r->getParsedBody();
        $ua = $r->getHeaderLine('User-Agent');
        $result = $this->service->create(
            $this->ctx($r),
            is_array($body) ? $body : [],
            $r->getHeaderLine('Idempotency-Key'),
            RateLimitMiddleware::clientIp($r),
            $ua === '' ? null : $ua,
        );
        $response = $this->responder->raw($result['body'], $result['status']);
        return $result['replayed'] ? $response->withHeader('Idempotent-Replayed', 'true') : $response;
    }

    public function show(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->service->get($this->ctx($r), (string) $r->getAttribute('uuid')));
    }

    public function status(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->service->status($this->ctx($r), (string) $r->getAttribute('uuid')));
    }

    public function mine(ServerRequestInterface $r): ResponseInterface
    {
        $result = $this->service->listMine($this->ctx($r), $r->getQueryParams());
        return $this->responder->collection($result['data'], $result['meta']);
    }

    private function ctx(ServerRequestInterface $r): AuthContext
    {
        /** @var AuthContext */
        return $r->getAttribute(AuthContext::ATTRIBUTE);
    }
}
