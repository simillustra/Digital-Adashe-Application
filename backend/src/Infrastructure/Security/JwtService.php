<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Security;

use DateTimeImmutable;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Builder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use Lcobucci\JWT\Validation\Validator;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * HS256 access tokens (PRD: "JWT access 15 m").
 *
 * Claims: iss, aud, sub (PersonalIdentity Uuid — never the numeric Id), jti,
 * iat, nbf, exp, Role ("MEMBER" in Phase 2; admin roles in Phase 5) and
 * sid (auth_session Uuid, lets logout / reset revoke access immediately).
 *
 * Validation pins the algorithm (SignedWith rejects "none" and alg swaps),
 * issuer, audience and time (StrictValidAt requires iat/nbf/exp).
 */
final class JwtService
{
    private readonly Sha256 $signer;
    private readonly InMemory $key;

    public function __construct(
        string $secret,
        private readonly string $issuer,
        private readonly string $audience,
        private readonly int $accessTtlSeconds,
        private readonly ClockInterface $clock,
    ) {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('JWT secret must be at least 32 bytes.');
        }
        $this->signer = new Sha256();
        $this->key = InMemory::plainText($secret);
    }

    public function accessTtl(): int
    {
        return $this->accessTtlSeconds;
    }

    public function issueAccessToken(string $subjectUuid, string $sessionUuid, string $role): string
    {
        $now = $this->clock->now();
        $now = $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s')); // whole seconds

        return (new Builder(new JoseEncoder(), ChainedFormatter::default()))
            ->issuedBy($this->issuer)
            ->permittedFor($this->audience)
            ->relatedTo($subjectUuid)
            ->identifiedBy(Random::uuid())
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($now->modify('+' . $this->accessTtlSeconds . ' seconds'))
            ->withClaim('Role', $role)
            ->withClaim('sid', $sessionUuid)
            ->getToken($this->signer, $this->key)
            ->toString();
    }

    /**
     * @return array{sub:string,sid:string,Role:string,exp:DateTimeImmutable}|null
     *         null for any invalid / expired / tampered token (caller answers 401).
     */
    public function parseAccessToken(string $jwt): ?array
    {
        if ($jwt === '' || strlen($jwt) > 4096) {
            return null;
        }
        try {
            $token = (new Parser(new JoseEncoder()))->parse($jwt);
        } catch (Throwable) {
            return null;
        }
        if (!$token instanceof UnencryptedToken) {
            return null;
        }

        $valid = (new Validator())->validate(
            $token,
            new SignedWith($this->signer, $this->key),
            new IssuedBy($this->issuer),
            new PermittedFor($this->audience),
            new StrictValidAt($this->clock),
        );
        if (!$valid) {
            return null;
        }

        $claims = $token->claims();
        $sub = $claims->get('sub');
        $sid = $claims->get('sid');
        $role = $claims->get('Role');
        $exp = $claims->get('exp');
        if (!is_string($sub) || !is_string($sid) || !is_string($role) || !$exp instanceof DateTimeImmutable) {
            return null;
        }
        return ['sub' => $sub, 'sid' => $sid, 'Role' => $role, 'exp' => $exp];
    }
}
