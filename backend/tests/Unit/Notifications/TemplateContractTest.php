<?php
declare(strict_types=1);

namespace Adashe\Tests\Unit\Notifications;

use Adashe\Notifications\NotificationException;
use Adashe\Notifications\TemplateRenderer;
use PHPUnit\Framework\TestCase;

/**
 * API-First PRD §7 contract test: every template key must render without PHP
 * errors for a full sample data set. Phase 2 ships auth.welcome and
 * auth.password_reset; later phases add their keys to SAMPLES.
 */
final class TemplateContractTest extends TestCase
{
    private const SAMPLES = [
        'auth.welcome' => ['FullName' => 'Adaobi Okonkwo', 'KycStatus' => 'PENDING'],
        'auth.password_reset' => ['FullName' => 'Adaobi Okonkwo', 'ResetUrl' => 'https://x.example/r#token=t', 'ExpiresInMinutes' => 60],
    ];

    private function renderer(): TemplateRenderer
    {
        return new TemplateRenderer(dirname(__DIR__, 3) . '/resources/templates');
    }

    public function testEveryTemplateRendersACompleteInlineHtmlDocument(): void
    {
        foreach (self::SAMPLES as $key => $data) {
            $html = $this->renderer()->render($key, $data);
            $this->assertStringStartsWith('<!DOCTYPE html>', ltrim($html), $key);
            $this->assertStringContainsString('</html>', $html, $key);
            $this->assertStringContainsString('Adaobi Okonkwo', $html, $key);
            $this->assertStringContainsString('Digital Adashe', $html, $key);
            $this->assertStringNotContainsString('<style', $html, $key);
        }
    }

    public function testEveryTemplateEscapesUserData(): void
    {
        $xss = '<script>alert("x")</script>';
        foreach (self::SAMPLES as $key => $data) {
            $data['FullName'] = $xss;
            $html = $this->renderer()->render($key, $data);
            $this->assertStringNotContainsString($xss, $html, $key);
            $this->assertStringContainsString('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', $html, $key);
        }
    }

    public function testResetUrlCannotBreakOutOfTheHrefAttribute(): void
    {
        $html = $this->renderer()->render('auth.password_reset', ['ResetUrl' => '" onmouseover="alert(1)'] + self::SAMPLES['auth.password_reset']);
        $this->assertStringNotContainsString('" onmouseover="', $html);
    }

    public function testRejectsUnknownAndTraversalKeys(): void
    {
        foreach (['../../etc/passwd', 'auth/welcome', 'missing.template', 'Auth.Welcome'] as $key) {
            try {
                $this->renderer()->render($key, []);
                $this->fail("Rendered: $key");
            } catch (NotificationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMissingDataFailsLoudly(): void
    {
        $this->expectException(NotificationException::class);
        $this->renderer()->render('auth.welcome', []);
    }
}
