<?php
declare(strict_types=1);

namespace Adashe\Domain\Board;

/**
 * Public referral codes (REQ-BC-002 "unique public referral link").
 * 10 characters like the PRD examples ("A1B2C3D4E5"), drawn with a CSPRNG from
 * an alphabet without look-alikes (no 0/O, 1/I/L) so codes survive being read
 * aloud or copied by hand. Uniqueness is enforced by uq_bc_referral; callers retry.
 */
final class ReferralCodeGenerator
{
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    public const LENGTH = 10;

    public function generate(): string
    {
        $max = strlen(self::ALPHABET) - 1;
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }
        return $code;
    }

    public static function normalise(string $raw): string
    {
        return strtoupper(trim($raw));
    }
}
