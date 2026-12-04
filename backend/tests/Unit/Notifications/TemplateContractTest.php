<?php
declare(strict_types=1);

namespace Adashe\Tests\Unit\Notifications;

use Adashe\Notifications\NotificationException;
use Adashe\Notifications\TemplateRenderer;
use PHPUnit\Framework\TestCase;

/**
 * API-First PRD §7 contract test: every template key must render without PHP
 * errors for a full sample data set. Phase 2: auth.welcome, auth.password_reset;
 * Phase 3: bc.created. Phase 4: board.graduated, payout.credited, reinsertion.completed.
 * Phase 5: kyc.verified, kyc.rejected, benefit.claim_update, security.alert. Phase 3B: payment.received, payment.failed.
 */
final class TemplateContractTest extends TestCase
{
    private const SAMPLES = [
        'auth.welcome' => ['FullName' => 'Adaobi Okonkwo', 'KycStatus' => 'PENDING'],
        'auth.password_reset' => ['FullName' => 'Adaobi Okonkwo', 'ResetUrl' => 'https://x.example/r#token=t', 'ExpiresInMinutes' => 60],
        'bc.created' => ['FullName' => 'Adaobi Okonkwo', 'ReferralCode' => 'A1B2C3D4E5', 'BoardName' => 'Bronze-3',
                         'CycleNumber' => 1, 'ContributionAmount' => '₦5,000.00'],
        // Phase 4
        'board.graduated' => ['FullName' => 'Adaobi Okonkwo', 'BoardName' => 'Bronze-1', 'Level' => 'L3',
                              'PayoutAmount' => 7500.0, 'ReferralCode' => 'A1B2C3D4E5'],
        'payout.credited' => ['FullName' => 'Adaobi Okonkwo', 'Amount' => 7500.0, 'Level' => 'L3',
                              'BoardName' => 'Bronze-1', 'IsReferralBonus' => false],
        'reinsertion.completed' => ['FullName' => 'Adaobi Okonkwo', 'GrossPayout' => 375000.0, 'ReinsertionFee' => 5000.0,
                                    'NetPayout' => 370000.0, 'NewCycleNumber' => 2, 'NewReferralCode' => 'Z9Y8X7W6V5'],
        // Phase 5
        'kyc.verified' => ['FullName' => 'Adaobi Okonkwo'],
        'kyc.rejected' => ['FullName' => 'Adaobi Okonkwo', 'Reason' => 'ID photo unreadable'],
        'benefit.claim_update' => ['FullName' => 'Adaobi Okonkwo', 'ItemName' => '50kg Rice Bag', 'Quantity' => 1,
                                   'Status' => 'FULFILLED', 'Notes' => 'Collected at warehouse on 12 Oct'],
        'security.alert' => ['Title' => 'Suspicious login spike', 'Category' => 'CYBER', 'Severity' => 'CRITICAL',
                             'Description' => 'Many failed logins from one ASN.', 'ReportedBy' => 'Adaobi Okonkwo',
                             'IncidentUuid' => '00000000-0000-4000-8000-000000000001'],
        // Phase 3B
        'payment.received' => ['FullName' => 'Adaobi Okonkwo', 'Amount' => '₦5,075.00', 'Provider' => 'Paystack',
                               'Reference' => 'DA-0123456789ABCDEF0123456789ABCDEF'],
        'payment.failed' => ['FullName' => 'Adaobi Okonkwo', 'Amount' => '₦5,075.00', 'Reason' => 'The payment provider reported that the payment failed.'],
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
            // every text value is attacker-controlled (names, reasons, notes, incident text …)
            $data = array_map(fn($v) => is_string($v) ? $xss : $v, $data);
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

    public function testPhase4TemplatesShowExactAmounts(): void
    {
        $r = $this->renderer();
        $this->assertStringContainsString('₦7,500.00', $r->render('board.graduated', self::SAMPLES['board.graduated']));
        $zero = $r->render('board.graduated', ['PayoutAmount' => 0.0] + self::SAMPLES['board.graduated']);
        $this->assertStringNotContainsString('Payout:', $zero, 'No payout line when the advance pays nothing (L2 without referral).');
        $this->assertStringContainsString('₦7,500.00', $r->render('payout.credited', self::SAMPLES['payout.credited']));
        $re = $r->render('reinsertion.completed', self::SAMPLES['reinsertion.completed']);
        foreach (['₦375,000.00', '₦5,000.00', '₦370,000.00', 'Z9Y8X7W6V5'] as $needle) {
            $this->assertStringContainsString($needle, $re);
        }
    }
}
