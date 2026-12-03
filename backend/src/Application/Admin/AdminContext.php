<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

/** The authenticated staff member (admin_user), attached by AdminAuthenticateMiddleware. */
final class AdminContext
{
    public function can(string $permission): bool
    {
        return Permissions::allows($this->role, $permission);
    }

    public const ATTRIBUTE = 'admin';

    /** Schema PRD admin_user.Role values; Admin Web PRD §2.1. */
    public const ROLES = ['SUPER_ADMIN', 'CEO', 'NETWORK_ADMIN', 'IDENTITY_OFFICER', 'TREASURER', 'RISK_MANAGER', 'MEMBER_WELFARE'];

    public function __construct(
        public readonly int $adminUserId,
        public readonly string $adminUserUuid,
        public readonly string $role,
        public readonly int $sessionId,
        public readonly bool $mustChangePassword = false,
    ) {
    }
}
