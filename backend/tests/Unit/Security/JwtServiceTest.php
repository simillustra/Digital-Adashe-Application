<?php
declare(strict_types=1);

namespace Adashe\Tests\Unit\Security;

use Adashe\Infrastructure\Clock\FrozenClock;
use Adashe\Infrastructure\Security\JwtService;
use PHPUnit\Framework\TestCase;

final class JwtServiceTest extends TestCase
{
    private const SECRET = 'unit-test-secret-0123456789abcdef0123456789';
    private const SUB = '0b6e4f00-1111-4222-8333-444455556666';

    private function svc(FrozenClock $clock, string $secret = self::SECRET, string $iss = 'iss', string $aud = 'aud'): JwtService
    {
        return new JwtService($secret, $iss, $aud, 900, $clock);
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public function testIssuesHs256TokenWithExpectedClaims(): void
    {
        $clock = new FrozenClock();
        $jwt = $this->svc($clock)->issueAccessToken(self::SUB, 'session-1', 'MEMBER');
        [$h, $p] = explode('.', $jwt);
        $header = json_decode(base64_decode(strtr($h, '-_', '+/')), true);
        $claims = json_decode(base64_decode(strtr($p, '-_', '+/')), true);

        $this->assertSame('HS256', $header['alg']);
        $this->assertSame(self::SUB, $claims['sub']);
        $this->assertSame('session-1', $claims['sid']);
        $this->assertSame('MEMBER', $claims['Role']);
        $this->assertSame(900, $claims['exp'] - $claims['iat']);   // PRD: access 15 m
        $this->assertArrayNotHasKey('Phone', $claims);
    }

    public function testParsesValidToken(): void
    {
        $svc = $this->svc(new FrozenClock());
        $claims = $svc->parseAccessToken($svc->issueAccessToken(self::SUB, 's', 'MEMBER'));
        $this->assertNotNull($claims);
        $this->assertSame(self::SUB, $claims['sub']);
    }

    public function testRejectsExpiredToken(): void
    {
        $clock = new FrozenClock();
        $svc = $this->svc($clock);
        $jwt = $svc->issueAccessToken(self::SUB, 's', 'MEMBER');
        $clock->advance('+901 seconds');
        $this->assertNull($svc->parseAccessToken($jwt));
    }

    public function testRejectsTokenFromTheFuture(): void
    {
        $clock = new FrozenClock();
        $jwt = $this->svc($clock)->issueAccessToken(self::SUB, 's', 'MEMBER');
        $earlier = new FrozenClock($clock->now()->modify('-120 seconds'));
        $this->assertNull($this->svc($earlier)->parseAccessToken($jwt));
    }

    public function testRejectsWrongKeyIssuerAudience(): void
    {
        $clock = new FrozenClock();
        $jwt = $this->svc($clock)->issueAccessToken(self::SUB, 's', 'MEMBER');
        $this->assertNull($this->svc($clock, str_repeat('z', 40))->parseAccessToken($jwt));
        $this->assertNull($this->svc($clock, self::SECRET, 'other-iss')->parseAccessToken($jwt));
        $this->assertNull($this->svc($clock, self::SECRET, 'iss', 'other-aud')->parseAccessToken($jwt));
    }

    public function testRejectsAlgNoneAndTampering(): void
    {
        $svc = $this->svc(new FrozenClock());
        $jwt = $svc->issueAccessToken(self::SUB, 's', 'MEMBER');
        [$h, $p, $s] = explode('.', $jwt);

        $this->assertNull($svc->parseAccessToken(self::b64('{"alg":"none","typ":"JWT"}') . ".$p."));
        $claims = json_decode(base64_decode(strtr($p, '-_', '+/')), true);
        $claims['Role'] = 'SUPER_ADMIN';
        $this->assertNull($svc->parseAccessToken("$h." . self::b64(json_encode($claims)) . ".$s"));
        $this->assertNull($svc->parseAccessToken('not.a.jwt'));
        $this->assertNull($svc->parseAccessToken(''));
    }

    public function testRefusesShortSecret(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new JwtService('too-short', 'iss', 'aud', 900, new FrozenClock());
    }
}
