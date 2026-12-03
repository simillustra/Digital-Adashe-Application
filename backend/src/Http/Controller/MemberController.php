<?php
declare(strict_types=1);

namespace Adashe\Http\Controller;

use Adashe\Application\Auth\AuthContext;
use Adashe\Application\Member\MemberBenefitService;
use Adashe\Application\Member\MemberReadService;
use Adashe\Application\Member\ProfileService;
use Adashe\Http\JsonResponder;
use Adashe\Http\Middleware\RateLimitMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Phase 7 member endpoints (additive to api-v1.0): profile, wallet, payouts, notifications, BC tree/history/referrals, benefits. */
final class MemberController
{
    public function __construct(
        private readonly ProfileService $profile,
        private readonly MemberReadService $reads,
        private readonly MemberBenefitService $benefits,
        private readonly JsonResponder $responder,
    ) {
    }

    public function me(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->profile->get($this->ctx($r)));
    }

    public function updateMe(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->profile->update($this->ctx($r), $this->body($r), $this->ip($r), $this->ua($r)));
    }

    public function changePassword(ServerRequestInterface $r): ResponseInterface
    {
        $this->profile->changePassword($this->ctx($r), $this->body($r), $this->ip($r), $this->ua($r));
        return $this->responder->data(['Message' => 'Password updated successfully.']);
    }

    public function wallet(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->reads->wallet($this->ctx($r)));
    }

    public function transactions(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->reads->transactions($this->ctx($r), $r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function payouts(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->reads->payouts($this->ctx($r), $r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function notifications(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->reads->notifications($this->ctx($r), $r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function markRead(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->reads->markRead($this->ctx($r), (int) $r->getAttribute('id'), $this->ip($r), $this->ua($r)));
    }

    public function markAllRead(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->reads->markAllRead($this->ctx($r), $this->ip($r), $this->ua($r)));
    }

    public function tree(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->reads->tree($this->ctx($r), (string) $r->getAttribute('uuid'), $r->getQueryParams()));
    }

    public function history(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->reads->history($this->ctx($r), (string) $r->getAttribute('uuid')));
    }

    public function referrals(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->reads->referrals($this->ctx($r), (string) $r->getAttribute('uuid'));
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function benefitCatalogue(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->benefits->catalogue($r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function benefitClaims(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->benefits->claims($this->ctx($r), $r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function submitBenefitClaim(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->benefits->submit($this->ctx($r), $this->body($r), $this->ip($r), $this->ua($r)), 201);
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
