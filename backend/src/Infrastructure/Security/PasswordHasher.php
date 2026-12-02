<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Security;

use RuntimeException;

/**
 * Argon2id password hashing (PROGRESS Phase 2: "Passwords hashed with Argon2id").
 * Cost parameters come from env so production can raise them without a deploy.
 */
final class PasswordHasher
{
    /** Pre-computed Argon2id hash used to equalise timing when a phone is unknown. */
    private ?string $dummyHash = null;

    public function __construct(
        private readonly int $memoryCost = 65536,   // KiB (64 MiB)
        private readonly int $timeCost = 4,
        private readonly int $threads = 1,
    ) {
        if (!defined('PASSWORD_ARGON2ID')) {
            throw new RuntimeException('PHP was built without Argon2id support (PASSWORD_ARGON2ID).');
        }
    }

    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, $this->options());
    }

    public function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID, $this->options());
    }

    /** Burn the same CPU as a real verify, for unknown accounts. */
    public function verifyDummy(string $password): void
    {
        $this->dummyHash ??= $this->hash(Random::token());
        password_verify($password, $this->dummyHash);
    }

    /** @return array{memory_cost:int,time_cost:int,threads:int} */
    private function options(): array
    {
        return ['memory_cost' => $this->memoryCost, 'time_cost' => $this->timeCost, 'threads' => $this->threads];
    }
}
