<?php
declare(strict_types=1);

namespace Adashe\Application\Auth;

/** The authenticated caller, attached to the request by AuthenticateMiddleware. */
final class AuthContext
{
    public const ATTRIBUTE = 'auth';

    public function __construct(
        public readonly int $personalIdentityId,
        public readonly string $personalIdentityUuid,
        public readonly int $sessionId,
        public readonly string $sessionUuid,
        public readonly string $role,
    ) {
    }
}
