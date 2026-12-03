<?php
declare(strict_types=1);

namespace Adashe\Http\Middleware;

use Adashe\Application\Admin\AdminContext;
use Adashe\Application\Admin\Permissions;
use Adashe\Http\Exception\ApiException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * RBAC gate for one admin route (API-First PRD REQ-SEC-02: "Admin endpoints additionally check Role claim
 * against required permission"). Runs after AdminAuthenticateMiddleware; 403 when the role lacks it.
 */
final class RequirePermissionMiddleware implements MiddlewareInterface
{
    public function __construct(public readonly string $permission)
    {
        if (!isset(Permissions::MAP[$permission])) {
            throw new \LogicException("Unknown permission $permission");
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $admin = $request->getAttribute(AdminContext::ATTRIBUTE);
        if (!$admin instanceof AdminContext) {
            throw ApiException::unauthenticated();
        }
        if (!$admin->can($this->permission)) {
            throw ApiException::forbidden('Your role is not allowed to perform this action.');
        }
        return $handler->handle($request);
    }
}
