<?php
declare(strict_types=1);

namespace Adashe\Tests\Unit\Notifications;

use Adashe\Notifications\NotificationException;
use Adashe\Notifications\NotificationMessage;
use Adashe\Notifications\PhpMailAdapter;
use Adashe\Notifications\TemplateRenderer;
use PHPUnit\Framework\TestCase;

/** API-First PRD §7: PhpMailAdapter tested with a double that captures HTML + headers instead of mail(). */
final class PhpMailAdapterTest extends TestCase
{
    /** @var list<array{string,string,string,string}> */
    private array $sent = [];

    private function adapter(bool $ok = true, bool $enabled = true): PhpMailAdapter
    {
        return new PhpMailAdapter(
            new TemplateRenderer(dirname(__DIR__, 3) . '/resources/templates'),
            $enabled,
            '"Digital Adashe" <noreply@digitaladashe.ng>',
            'support@digitaladashe.ng',
            function (string $to, string $subject, string $html, string $headers) use ($ok): bool {
                $this->sent[] = [$to, $subject, $html, $headers];
                return $ok;
            },
        );
    }

    private static function msg(array $o = []): NotificationMessage
    {
        return new NotificationMessage(
            channel: 'email',
            to: $o['to'] ?? 'adaobi@example.com',
            templateKey: 'auth.password_reset',
            templateData: ['FullName' => 'Adaobi Okonkwo', 'ResetUrl' => 'https://app.example/reset#token=abc', 'ExpiresInMinutes' => 60],
            subject: $o['subject'] ?? 'Reset your Digital Adashe password',
        );
    }

    public function testChannelIsEmail(): void
    {
        $this->assertSame('email', $this->adapter()->channel());
        $this->assertTrue($this->adapter()->isEnabled());
        $this->assertFalse($this->adapter(enabled: false)->isEnabled());
    }

    public function testSendsInlineHtmlWithPrdHeaders(): void
    {
        $result = $this->adapter()->send(self::msg());
        $this->assertTrue($result->success);
        $this->assertSame('email', $result->channel);
        $this->assertMatchesRegularExpression('/^<[0-9a-f-]{36}@digitaladashe>$/', (string) $result->providerMessageId);

        [$to, $subject, $html, $headers] = $this->sent[0];
        $this->assertSame('adaobi@example.com', $to);
        $this->assertSame('Reset your Digital Adashe password', mb_decode_mimeheader($subject));
        foreach (['MIME-Version: 1.0', 'Content-type: text/html; charset=UTF-8', 'From: "Digital Adashe" <noreply@digitaladashe.ng>',
                  'Reply-To: support@digitaladashe.ng', 'X-Mailer: DigitalAdashe/1.0'] as $h) {
            $this->assertStringContainsString($h, $headers);
        }
        $this->assertStringStartsWith('<!DOCTYPE html>', ltrim($html));
        $this->assertStringContainsString('https://app.example/reset#token=abc', $html);
        $this->assertStringNotContainsString('<link', $html);   // all CSS inline
        $this->assertStringNotContainsString('<style', $html);
    }

    public function testMailFailureIsReportedNotThrown(): void
    {
        $result = $this->adapter(false)->send(self::msg());
        $this->assertFalse($result->success);
        $this->assertSame('mail() returned false', $result->error);
    }

    public function testBlocksRecipientHeaderInjection(): void
    {
        foreach (["victim@example.com\r\nBcc: all@example.com", 'a@example.com, b@example.com', 'not-an-email'] as $to) {
            try {
                $this->adapter()->send(self::msg(['to' => $to]));
                $this->fail("Accepted recipient: $to");
            } catch (NotificationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $this->sent);
    }

    public function testStripsNewlinesFromSubject(): void
    {
        $this->adapter()->send(self::msg(['subject' => "Hello\r\nBcc: evil@example.com"]));
        $this->assertStringNotContainsString("\r\nBcc:", $this->sent[0][1]);
        $this->assertStringNotContainsString("Bcc:", $this->sent[0][3]);
    }
}
