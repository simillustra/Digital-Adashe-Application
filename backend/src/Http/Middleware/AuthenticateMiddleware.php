<?php
declare(strict_types=1);

namespace Adashe\Http\Middleware;

use Adashe\Application\Auth\AuthContext;
use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Persistence\AuthSessionRepository;
use Adashe\Infrastructure\Persistence\PersonalIdentityRepository;
use Adashe\Infrastructure\Security\JwtService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Bearer access-token check (PRD REQ-SEC-01).
 * Valid = good signature/iss/aud/time AND the session (sid) is not revoked AND
 * the member still exists and is ACTIVE. Otherwise 401 (or 403 for a
 * suspended/closed account).
 */
final class AuthenticateMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly JwtService $jwt,
        private readonly AuthSessionRepository $sessions,
        private readonly PersonalIdentityRepository $identities,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $header = $request->getHeaderLine('Authorization');
        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            throw ApiException::unauthenticated();
        }
        $claims = $this->jwt->parseAccessToken($m[1]);
        if ($claims === null) {
            throw ApiException::unauthenticated('Invalid or expired access token.');
        }

        $session = $this->sessions->findActiveSessionByUuid($claims['sid']);
        $identity = $this->identities->findByUuid($claims['sub']);
        if ($session === null || $identity === null || (int) $session['PersonalIdentityId'] !== (int) $identity['Id']) {
            throw ApiException::unauthenticated('Session is no longer valid.');
        }
        if ($identity['AccountStatus'] !== 'ACTIVE') {
            throw ApiException::forbidden('Account is not active.');
        }

        return $handler->handle($request->withAttribute(AuthContext::ATTRIBUTE, new AuthContext(
            (int) $identity['Id'], (string) $identity['Uuid'], (int) $session['Id'], (string) $session['Uuid'], $claims['Role'],
        )));
    }
}
