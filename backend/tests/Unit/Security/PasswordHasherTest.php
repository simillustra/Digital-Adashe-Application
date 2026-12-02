<?php
declare(strict_types=1);

namespace Adashe\Tests\Unit\Security;

use Adashe\Infrastructure\Security\PasswordHasher;
use PHPUnit\Framework\TestCase;

final class PasswordHasherTest extends TestCase
{
    public function testUsesArgon2id(): void
    {
        $h = new PasswordHasher(8192, 1, 1);
        $hash = $h->hash('SecurePass1!');
        $this->assertStringStartsWith('$argon2id$', $hash);
        $this->assertSame('argon2id', password_get_info($hash)['algoName']);
        $this->assertTrue($h->verify('SecurePass1!', $hash));
        $this->assertFalse($h->verify('securepass1!', $hash));
    }

    public function testSaltsEveryHash(): void
    {
        $h = new PasswordHasher(8192, 1, 1);
        $this->assertNotSame($h->hash('same'), $h->hash('same'));
    }

    public function testFlagsRehashWhenCostChangesOrAlgorithmIsWeaker(): void
    {
        $old = (new PasswordHasher(8192, 1, 1))->hash('pw-12345678');
        $this->assertTrue((new PasswordHasher(65536, 4, 1))->needsRehash($old));
        $this->assertFalse((new PasswordHasher(8192, 1, 1))->needsRehash($old));
        $this->assertTrue((new PasswordHasher(8192, 1, 1))->needsRehash(password_hash('pw', PASSWORD_BCRYPT)));
    }

    public function testDefaultCostIsAtLeastOwaspMinimum(): void
    {
        $info = password_get_info((new PasswordHasher())->hash('x'));
        $this->assertGreaterThanOrEqual(19456, $info['options']['memory_cost']);   // OWASP: >= 19 MiB
        $this->assertGreaterThanOrEqual(2, $info['options']['time_cost']);
    }
}
