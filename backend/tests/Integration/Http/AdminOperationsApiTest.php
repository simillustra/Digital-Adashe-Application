<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Infrastructure\Security\Random;
use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;

/** Phase 5 deliverable 5 — risk fund + claims; benefits + benefit claims; security incidents (basic). */
final class AdminOperationsApiTest extends ApiTestCase
{
    use AdminFixtures;

    private function riskClaim(string $category, string $amount, ?int $piId = null): string
    {
        $uuid = Random::uuid();
        self::$pdo->prepare("INSERT INTO risk_claim (Uuid, PersonalIdentityId, Category, AmountRequested, Description) VALUES (?, ?, ?, ?, 'test claim')")
            ->execute([$uuid, $piId, $category, $amount]);
        return $uuid;
    }

    public function testRiskFundAllocateAndClaimWorkflowPaysFromTheFund(): void
    {
        $rm = $this->adminLogin('RISK_MANAGER');
        $before = (string) $this->scalar('SELECT COALESCE((SELECT BalanceAfter FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1), 0.00)');

        $this->assertSame(422, $this->call('POST', '/api/v1/admin/risk-fund/allocate', ['Amount' => -5, 'Description' => 'bad'], self::bearer($rm['token']))['status']);
        $this->assertSame(422, $this->call('POST', '/api/v1/admin/risk-fund/allocate', ['Amount' => '10.555', 'Description' => 'three decimals'], self::bearer($rm['token']))['status']);
        $al = $this->call('POST', '/api/v1/admin/risk-fund/allocate', ['Amount' => 67000.00, 'Description' => '10% of network #12 surplus'], self::bearer($rm['token']));
        $this->assertSame(201, $al['status'], json_encode($al['json']) . $this->serverLog());
        $this->assertSame(67000.0, $al['json']['data']['Amount']);
        $expected = (string) $this->scalar('SELECT CAST(? AS DECIMAL(15,2)) + 67000.00', [$before]);
        $this->assertSame($expected, (string) $this->scalar('SELECT BalanceAfter FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1'));
        $this->assertSame($rm['id'], (int) $this->scalar('SELECT ApprovedBy FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1'));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'RISK_FUND_ALLOCATION_RECORDED' AND ActorId = ?", [$rm['id']]));

        $fund = $this->call('GET', '/api/v1/admin/risk-fund', null, self::bearer($rm['token']));
        $this->assertEquals((float) $expected, $fund['json']['data']['CurrentBalance']);
        $this->assertSame('INFLOW', $fund['json']['data']['RecentMovements'][0]['Type']);

        // claim: SUBMITTED → UNDER_REVIEW → APPROVED (50000) → PAID (OUTFLOW 50000)
        $m = $this->memberWithBc();
        $claim = $this->riskClaim('DEATH', '60000.00', $m['piId']);
        $url = "/api/v1/admin/risk-claims/$claim";
        $this->assertSame(422, $this->call('PATCH', $url, ['Status' => 'APPROVED', 'AmountApproved' => 50000], self::bearer($rm['token']))['status'], 'must be reviewed first');
        $this->assertSame(200, $this->call('PATCH', $url, ['Status' => 'UNDER_REVIEW'], self::bearer($rm['token']))['status']);
        $this->assertSame(422, $this->call('PATCH', $url, ['Status' => 'APPROVED'], self::bearer($rm['token']))['status'], 'AmountApproved required');
        $this->assertSame(422, $this->call('PATCH', $url, ['Status' => 'APPROVED', 'AmountApproved' => 70000], self::bearer($rm['token']))['status'], 'cannot exceed AmountRequested');
        $ap = $this->call('PATCH', $url, ['Status' => 'APPROVED', 'AmountApproved' => 50000.00, 'Notes' => 'Verified hardship — approved by committee'], self::bearer($rm['token']));
        $this->assertSame(200, $ap['status']);
        $this->assertSame(50000.0, $ap['json']['data']['AmountApproved']);
        $this->assertSame('Verified hardship — approved by committee', $ap['json']['data']['Notes']);
        $this->assertSame('Test RISK_MANAGER', $ap['json']['data']['ReviewedBy']);

        $paid = $this->call('PATCH', $url, ['Status' => 'PAID'], self::bearer($rm['token']));
        $this->assertSame(200, $paid['status'], json_encode($paid['json']) . $this->serverLog());
        $out = $this->row("SELECT l.* FROM risk_fund_ledger l JOIN risk_claim c ON c.Id = l.RelatedClaimId WHERE c.Uuid = ?", [$claim]);
        $this->assertSame('OUTFLOW', $out['Type']);
        $this->assertSame('50000.00', $out['Amount']);
        $this->assertSame('DEATH', $out['Category']);
        $this->assertSame((string) $this->scalar('SELECT CAST(? AS DECIMAL(15,2)) - 50000.00', [$expected]), $out['BalanceAfter']);
        $this->assertSame(422, $this->call('PATCH', $url, ['Status' => 'PAID'], self::bearer($rm['token']))['status'], 'PAID is final');

        foreach (['RISK_CLAIM_UNDER_REVIEW', 'RISK_CLAIM_APPROVED', 'RISK_CLAIM_PAID'] as $action) {
            $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = ? AND EntityType = 'risk_claim'
                AND EntityId = (SELECT Id FROM risk_claim WHERE Uuid = ?)", [$action, $claim]), $action);
        }
    }

    public function testRiskFundCannotGoNegative(): void
    {
        $sa = $this->adminToken('SUPER_ADMIN');
        $balance = (float) $this->scalar('SELECT COALESCE((SELECT BalanceAfter FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1), 0)');
        $claim = $this->riskClaim('DISASTER', number_format($balance + 1000, 2, '.', ''));
        $url = "/api/v1/admin/risk-claims/$claim";
        $this->call('PATCH', $url, ['Status' => 'UNDER_REVIEW'], self::bearer($sa));
        $this->call('PATCH', $url, ['Status' => 'APPROVED', 'AmountApproved' => $balance + 1000], self::bearer($sa));
        $r = $this->call('PATCH', $url, ['Status' => 'PAID'], self::bearer($sa));
        $this->assertSame(422, $r['status']);
        $this->assertSame('APPROVED', $this->scalar('SELECT Status FROM risk_claim WHERE Uuid = ?', [$claim]));
        $this->assertSame(422, $this->call('PATCH', '/api/v1/admin/risk-claims/' . $this->riskClaim('DEATH', '10.00'), ['Status' => 'REJECTED'], self::bearer($sa))['status'],
            'REJECTED needs Notes (and a review first)');
        $list = $this->call('GET', '/api/v1/admin/risk-claims?status=APPROVED', null, self::bearer($sa));
        $this->assertContains($claim, array_column($list['json']['data'], 'Uuid'));
    }

    public function testBenefitsCatalogueAndClaimWorkflowWithStockAndNotification(): void
    {
        $mw = $this->adminLogin('MEMBER_WELFARE');
        $this->assertSame(422, $this->call('POST', '/api/v1/admin/benefits', ['Name' => 'X', 'Category' => 'CARS'], self::bearer($mw['token']))['status']);
        $c = $this->call('POST', '/api/v1/admin/benefits', ['Name' => '50kg Rice Bag', 'Category' => 'FOOD', 'Description' => 'Premium long-grain rice',
            'UnitValue' => 45000.00, 'StockQuantity' => 2], self::bearer($mw['token']));
        $this->assertSame(201, $c['status'], json_encode($c['json']));
        $item = $c['json']['data'];
        $this->assertSame(45000.0, $item['UnitValue']);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'BENEFIT_ITEM_CREATED' AND EntityId = ?", [$item['Id']]));
        $l = $this->call('GET', '/api/v1/admin/benefits?category=FOOD&is_active=true&per_page=100', null, self::bearer($mw['token']));
        $this->assertContains($item['Id'], array_column($l['json']['data'], 'Id'));

        $m = $this->memberWithBc();
        $claim = Random::uuid();
        self::$pdo->prepare('INSERT INTO benefit_claim (Uuid, PersonalIdentityId, BenefitItemId, Quantity) VALUES (?, ?, ?, 2)')->execute([$claim, $m['piId'], $item['Id']]);
        $url = "/api/v1/admin/benefit-claims/$claim";
        $this->assertSame(422, $this->call('PATCH', $url, ['Status' => 'FULFILLED'], self::bearer($mw['token']))['status'], 'approve first');
        $this->assertSame(200, $this->call('PATCH', $url, ['Status' => 'APPROVED'], self::bearer($mw['token']))['status']);
        $f = $this->call('PATCH', $url, ['Status' => 'FULFILLED', 'Notes' => 'Collected at warehouse on 12 Oct'], self::bearer($mw['token']));
        $this->assertSame(200, $f['status']);
        $this->assertSame('FULFILLED', $f['json']['data']['Status']);
        $this->assertSame(0, (int) $this->scalar('SELECT StockQuantity FROM benefit_item WHERE Id = ?', [$item['Id']]), 'stock 2 − 2');
        $this->assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM notification WHERE PersonalIdentityId = ? AND TemplateKey = 'benefit.claim_update' AND Status = 'SENT'", [$m['piId']]));
        $this->assertNotEmpty(array_filter($this->mails, fn($x) => $x['to'] === $m['email'] && str_contains($x['html'], 'Collected at warehouse')));

        // out of stock → 422, nothing changes
        $claim2 = Random::uuid();
        self::$pdo->prepare("INSERT INTO benefit_claim (Uuid, PersonalIdentityId, BenefitItemId, Quantity, Status) VALUES (?, ?, ?, 1, 'APPROVED')")->execute([$claim2, $m['piId'], $item['Id']]);
        $this->assertSame(422, $this->call('PATCH', "/api/v1/admin/benefit-claims/$claim2", ['Status' => 'FULFILLED'], self::bearer($mw['token']))['status']);
        $this->assertSame(422, $this->call('PATCH', "/api/v1/admin/benefit-claims/$claim2", ['Status' => 'REJECTED'], self::bearer($mw['token']))['status'], 'Notes required');
        $this->assertSame(200, $this->call('PATCH', "/api/v1/admin/benefit-claims/$claim2", ['Status' => 'REJECTED', 'Notes' => 'Out of stock'], self::bearer($mw['token']))['status']);
        // CEO reads, cannot write
        $ceo = $this->adminToken('CEO');
        $this->assertSame(200, $this->call('GET', '/api/v1/admin/benefit-claims?status=REJECTED', null, self::bearer($ceo))['status']);
        $this->assertSame(403, $this->call('POST', '/api/v1/admin/benefits', ['Name' => 'Oil', 'Category' => 'FOOD'], self::bearer($ceo))['status']);
    }

    public function testSecurityIncidentsCreateAssignResolveAndCriticalAlert(): void
    {
        $this->boot(null, 'sync', ['SECURITY_ALERT_EMAILS' => 'security@adashe.test, not-an-email']);
        $ceo = $this->adminLogin('CEO');
        $c = $this->call('POST', '/api/v1/admin/security-incidents', ['Title' => 'Suspicious login spike from unknown ASN', 'Category' => 'CYBER',
            'Severity' => 'CRITICAL', 'Description' => 'Many failed staff logins'], self::bearer($ceo['token']));
        $this->assertSame(201, $c['status'], json_encode($c['json']) . $this->serverLog());
        $inc = $c['json']['data'];
        $this->assertSame('OPEN', $inc['Status']);
        $this->assertSame('Test CEO', $inc['ReportedBy']);
        $alerts = array_values(array_filter($this->mails, fn($m) => $m['to'] === 'security@adashe.test'));
        $this->assertCount(1, $alerts, 'security.alert to the configured contact only (invalid addresses ignored)');
        $this->assertStringContainsString('CRITICAL', $alerts[0]['subject']);

        $url = "/api/v1/admin/security-incidents/{$inc['Uuid']}";
        $this->assertSame(422, $this->call('PATCH', $url, [], self::bearer($ceo['token']))['status']);
        $a = $this->call('PATCH', $url, ['Status' => 'INVESTIGATING', 'AssignedTo' => 'Cyber unit — DSS'], self::bearer($ceo['token']));
        $this->assertSame(200, $a['status']);
        $this->assertSame('Cyber unit — DSS', $a['json']['data']['AssignedTo']);
        $res = $this->call('PATCH', $url, ['Status' => 'RESOLVED'], self::bearer($ceo['token']));
        $this->assertNotNull($res['json']['data']['ResolvedAt']);
        $this->assertSame(200, $this->call('PATCH', $url, ['Status' => 'CLOSED'], self::bearer($ceo['token']))['status']);
        $this->assertSame(422, $this->call('PATCH', $url, ['Status' => 'OPEN'], self::bearer($ceo['token']))['status'], 'CLOSED is final');
        $this->assertSame(3, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'SECURITY_INCIDENT_UPDATED' AND ActorId = ?", [$ceo['id']]));

        $l = $this->call('GET', '/api/v1/admin/security-incidents?severity=critical&status=CLOSED', null, self::bearer($ceo['token']));
        $this->assertContains($inc['Uuid'], array_column($l['json']['data'], 'Uuid'));
        // a LOW incident sends no alert
        $before = count($this->mails);
        $this->call('POST', '/api/v1/admin/security-incidents', ['Title' => 'Broken gate lock', 'Category' => 'PHYSICAL', 'Severity' => 'LOW', 'Description' => 'Office gate'], self::bearer($ceo['token']));
        $this->assertCount($before, $this->mails);
    }
}
