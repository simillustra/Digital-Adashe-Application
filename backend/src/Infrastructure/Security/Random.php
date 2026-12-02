<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Security;

/** CSPRNG helpers. */
final class Random
{
    /** Opaque, URL-safe token with 256 bits of entropy. */
    public static function token(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /** RFC 4122 version-4 UUID. */
    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** Tokens are stored only as SHA-256 hex digests. */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
