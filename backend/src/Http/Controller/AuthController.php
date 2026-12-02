<?php
declare(strict_types=1);

namespace Adashe\Http\Controller;

use Adashe\Application\Auth\AuthContext;
use Adashe\Application\Auth\AuthService;
use Adashe\Http\JsonResponder;
use Adashe\Http\Middleware\RateLimitMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Thin HTTP adapter over AuthService — Detailed Endpoints PRD §2. */
final class AuthController
{
    public function __construct(private readonly AuthService $auth, private readonly JsonResponder $responder)
    {
    }

    public function register(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->auth->register($this->body($r), $this->ip($r), $this->ua($r)), 201);
    }

    public function login(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->auth->login($this->body($r), $this->ip($r), $this->ua($r)));
    }

    public function refresh(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->auth->refresh($this->body($r), $this->ip($r), $this->ua($r)));
    }

    public function logout(ServerRequestInterface $r): ResponseInterface
    {
        $this->auth->logout($this->ctx($r), $this->ip($r), $this->ua($r));
        return $this->responder->noContent();
    }

    public function forgot(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data(['Message' => $this->auth->forgotPassword($this->body($r), $this->ip($r), $this->ua($r))]);
    }

    public function reset(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data(['Message' => $this->auth->resetPassword($this->body($r), $this->ip($r), $this->ua($r))]);
    }

    public function me(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->auth->me($this->ctx($r)));
    }

    /** @return array<string,mixed> */
    private function body(ServerRequestInterface $r): array
    {
        $b = $r->getParsedBody();
        return is_array($b) ? $b : [];
    }

    private function ctx(ServerRequestInterface $r): AuthContext
    {
        /** @var AuthContext */
        return $r->getAttribute(AuthContext::ATTRIBUTE);
    }

    private function ip(ServerRequestInterface $r): string
    {
        return RateLimitMiddleware::clientIp($r);
    }

    private function ua(ServerRequestInterface $r): ?string
    {
        $ua = $r->getHeaderLine('User-Agent');
        return $ua === '' ? null : $ua;
    }
}
