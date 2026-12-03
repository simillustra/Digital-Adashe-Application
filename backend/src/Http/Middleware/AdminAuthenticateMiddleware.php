<?php
declare(strict_types=1);

namespace Adashe\Http\Middleware;

use Adashe\Application\Admin\AdminContext;
use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Security\JwtService;
use PDO;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Admin bearer check: admin-audience JWT + live admin_session + active admin_user.
 * The role is read from admin_user (not trusted from the token), so a role
 * change or deactivation applies immediately.
 */
final class AdminAuthenticateMiddleware implements MiddlewareInterface
{
    public const ALLOWED_BEFORE_PASSWORD_CHANGE = ['/api/v1/admin/auth/me', '/api/v1/admin/auth/password', '/api/v1/admin/auth/logout'];

    public function __construct(private readonly JwtService $adminJwt, private readonly PDO $pdo, private readonly ClockInterface $clock)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!preg_match('/^Bearer\s+(\S+)$/i', $request->getHeaderLine('Authorization'), $m)) {
            throw ApiException::unauthenticated();
        }
        $claims = $this->adminJwt->parseAccessToken($m[1]);
        if ($claims === null) {
            throw ApiException::unauthenticated('Invalid or expired access token.');
        }
        $q = $this->pdo->prepare(
            'SELECT s.Id AS SessionId, a.Id, a.Uuid, a.Role, a.IsActive, a.MustChangePassword
               FROM admin_session s JOIN admin_user a ON a.Id = s.AdminUserId
              WHERE s.Uuid = ? AND a.Uuid = ? AND s.RevokedAt IS NULL AND s.ExpiresAt > ?'
        );
        $q->execute([$claims['sid'], $claims['sub'], DbTime::format($this->clock->now())]);
        $row = $q->fetch();
        if (!$row) {
            throw ApiException::unauthenticated('Session is no longer valid.');
        }
        if ((int) $row['IsActive'] !== 1) {
            throw ApiException::forbidden('Account is deactivated.');
        }
        $must = (int) $row['MustChangePassword'] === 1;
        // Admin Web PRD §2.3: a reset/invited staff member must change the password before doing anything else.
        if ($must && !in_array($request->getUri()->getPath(), self::ALLOWED_BEFORE_PASSWORD_CHANGE, true)) {
            throw new ApiException(403, 'PASSWORD_CHANGE_REQUIRED', 'You must change your password before continuing.');
        }
        return $handler->handle($request->withAttribute(AdminContext::ATTRIBUTE,
            new AdminContext((int) $row['Id'], (string) $row['Uuid'], (string) $row['Role'], (int) $row['SessionId'], $must)));
    }
}
