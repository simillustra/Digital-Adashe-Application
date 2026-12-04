<?php
declare(strict_types=1);

namespace Adashe\Http\Controller;

use Adashe\Application\Auth\AuthContext;
use Adashe\Application\Payment\PaymentService;
use Adashe\Http\JsonResponder;
use Adashe\Http\Middleware\RateLimitMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Payments PRD §7.1 — contribution pay-in + provider webhooks (Phase 3B). */
final class PaymentController
{
    public function __construct(private readonly PaymentService $service, private readonly JsonResponder $responder)
    {
    }

    public function quote(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->service->quote());
    }

    public function initiate(ServerRequestInterface $r): ResponseInterface
    {
        $body = $r->getParsedBody();
        $result = $this->service->initiate($this->ctx($r), is_array($body) ? $body : [], $r->getHeaderLine('Idempotency-Key'),
            RateLimitMiddleware::clientIp($r), $this->ua($r));
        $response = $this->responder->data($result['data'], $result['status']);
        return $result['replayed'] ? $response->withHeader('Idempotent-Replayed', 'true') : $response;
    }

    public function show(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->service->show($this->ctx($r), (string) $r->getAttribute('uuid')));
    }

    public function verify(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->service->verify($this->ctx($r), (string) $r->getAttribute('uuid'),
            RateLimitMiddleware::clientIp($r), $this->ua($r)));
    }

    public function webhook(ServerRequestInterface $r): ResponseInterface
    {
        $body = $r->getParsedBody();
        $stream = $r->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $raw = $stream->getContents();   // the exact bytes: provider signatures are computed over them
        return $this->responder->data($this->service->webhook((string) $r->getAttribute('provider'), is_array($body) ? $body : [],
            $r->getHeaders(), $raw, RateLimitMiddleware::clientIp($r), $this->ua($r)));
    }

    private function ctx(ServerRequestInterface $r): AuthContext
    {
        /** @var AuthContext */
        return $r->getAttribute(AuthContext::ATTRIBUTE);
    }

    private function ua(ServerRequestInterface $r): ?string
    {
        $ua = $r->getHeaderLine('User-Agent');
        return $ua === '' ? null : $ua;
    }
}
