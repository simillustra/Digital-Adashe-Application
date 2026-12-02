<?php
declare(strict_types=1);

namespace Adashe\Tests\Unit\Notifications;

use Adashe\Notifications\NotificationAdapterInterface;
use Adashe\Notifications\NotificationException;
use Adashe\Notifications\NotificationMessage;
use Adashe\Notifications\NotificationResult;
use Adashe\Notifications\NotificationService;
use PHPUnit\Framework\TestCase;

/** API-First PRD §2.8 / §8 — routing by channel; new adapters need no service changes. */
final class NotificationServiceTest extends TestCase
{
    private static function fake(string $channel, bool $enabled = true, ?\Throwable $throw = null): NotificationAdapterInterface
    {
        return new class ($channel, $enabled, $throw) implements NotificationAdapterInterface {
            /** @var list<NotificationMessage> */
            public array $sent = [];
            public function __construct(private string $c, private bool $e, private ?\Throwable $t) {}
            public function channel(): string { return $this->c; }
            public function isEnabled(): bool { return $this->e; }
            public function send(NotificationMessage $m): NotificationResult
            {
                if ($this->t) { throw $this->t; }
                $this->sent[] = $m;
                return new NotificationResult(true, $this->c, 'id-1');
            }
        };
    }

    private static function msg(string $channel): NotificationMessage
    {
        return new NotificationMessage($channel, 'x', 'auth.password_reset', []);
    }

    public function testRoutesToTheMatchingEnabledAdapterOnly(): void
    {
        $email = self::fake('email');
        $sms = self::fake('sms');
        $svc = new NotificationService([$email, $sms]);

        $this->assertTrue($svc->send(self::msg('sms'))->success);
        $this->assertCount(1, $sms->sent);
        $this->assertCount(0, $email->sent);   // PRD §8: email adapter not invoked
    }

    public function testDisabledOrMissingAdapterFailsGracefully(): void
    {
        $svc = new NotificationService([self::fake('email', false)]);
        $r = $svc->send(self::msg('email'));
        $this->assertFalse($r->success);
        $this->assertSame('No enabled adapter', $r->error);
        $this->assertSame('No enabled adapter', $svc->send(self::msg('push'))->error);
    }

    public function testAdapterHardFailureBecomesAFailedResult(): void
    {
        $svc = new NotificationService([self::fake('email', true, new NotificationException('smtp down'))]);
        $r = $svc->send(self::msg('email'));
        $this->assertFalse($r->success);
        $this->assertSame('smtp down', $r->error);
    }

    public function testSendManyFansOut(): void
    {
        $svc = new NotificationService([self::fake('email'), self::fake('push')]);
        $results = $svc->sendMany([self::msg('email'), self::msg('push')]);
        $this->assertSame([true, true], array_map(fn($r) => $r->success, $results));
    }
}
