<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use PDO;
use Psr\Clock\ClockInterface;

/**
 * GET /admin/settings, PATCH /admin/settings/{key} — SUPER_ADMIN only, every change audited.
 *
 * Money settings are LOCKED (422): the programme fixes every amount to the PRD (contribution 5000, fee 5000,
 * L2 1250 … L9 375000) and the engine reads them from fn_GetPayoutAmount / sp_*, not from system_setting.
 * Changing the row would show a number the system does not pay. See PHASE5_NOTES §5.
 */
final class SettingsService
{
    use Transactional;

    public const LOCKED = ['CONTRIBUTION_AMOUNT', 'REINSERTION_FEE', 'REFERRAL_BONUS_L2',
        'PAYOUT_L3', 'PAYOUT_L4', 'PAYOUT_L5', 'PAYOUT_L6', 'PAYOUT_L7', 'PAYOUT_L8', 'PAYOUT_L9_GROSS'];
    private const DAYS = ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @return list<array<string,mixed>> */
    public function list(): array
    {
        $rows = $this->pdo->query('SELECT s.*, a.FullName AS UpdatedByName FROM system_setting s LEFT JOIN admin_user a ON a.Id = s.UpdatedBy ORDER BY s.SettingKey')->fetchAll();
        return array_map([$this, 'view'], $rows);
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function update(AdminContext $admin, string $key, array $in, ?string $ip, ?string $ua): array
    {
        $key = strtoupper($key);
        $b = new BodyInput($in);
        $value = $b->string('SettingValue', true, 1000);
        $b->check();

        return $this->view($this->transaction(function () use ($admin, $key, $value, $ip, $ua): array {
            $q = $this->pdo->prepare('SELECT * FROM system_setting WHERE SettingKey = ? FOR UPDATE');
            $q->execute([$key]);
            $s = $q->fetch() ?: throw ApiException::notFound('Setting not found.');
            if (in_array($key, self::LOCKED, true)) {
                throw BodyInput::rule("$key is fixed by the PRD and used directly by the payout engine; it cannot be changed here.", 'SettingKey');
            }
            $value = match ($key) {
                'RISK_FUND_TARGET_PCT' => preg_match('/^(100|\d{1,2})(\.\d{1,2})?$/', $value) ? $value
                    : throw ApiException::validation(['SettingValue' => ['RISK_FUND_TARGET_PCT must be a percentage between 0 and 100.']]),
                // Phase 3B fee settings (Payments PRD §5): validated so a quote can never show a malformed amount.
                'CONTRIBUTION_PROCESSING_FEE_FIXED' => preg_match('/^\d{1,9}(\.\d{1,2})?$/', $value) ? number_format((float) $value, 2, '.', '')
                    : throw ApiException::validation(['SettingValue' => ['CONTRIBUTION_PROCESSING_FEE_FIXED must be an amount in NGN, e.g. 50.00.']]),
                'CONTRIBUTION_PROCESSING_FEE_PERCENT' => preg_match('/^(100(\.0{1,4})?|\d{1,2}(\.\d{1,4})?)$/', $value) ? $value
                    : throw ApiException::validation(['SettingValue' => ['CONTRIBUTION_PROCESSING_FEE_PERCENT must be a percentage between 0 and 100, e.g. 1.5.']]),
                'CONTRIBUTION_FEE_ABSORBED' => in_array(strtolower($value), ['true', 'false'], true) ? strtolower($value)
                    : throw ApiException::validation(['SettingValue' => ['CONTRIBUTION_FEE_ABSORBED must be true or false.']]),
                'PAYMENT_INTENT_TTL_MINUTES' => ctype_digit($value) && (int) $value >= 5 && (int) $value <= 1440 ? (string) (int) $value
                    : throw ApiException::validation(['SettingValue' => ['PAYMENT_INTENT_TTL_MINUTES must be a whole number of minutes between 5 and 1440.']]),
                'WEEKLY_PAYOUT_DAY' => in_array(strtoupper($value), self::DAYS, true) ? strtoupper($value)
                    : throw ApiException::validation(['SettingValue' => ['WEEKLY_PAYOUT_DAY must be a day of the week (e.g. FRIDAY).']]),
                // Phase 4 Domain Rules §6 commission fallback (the admin screen for it is Phase 5).
                'COMMISSION_FALLBACK_POLICY' => in_array(strtoupper($value), \Adashe\Application\Board\CommissionService::POLICIES, true) ? strtoupper($value)
                    : throw ApiException::validation(['SettingValue' => ['COMMISSION_FALLBACK_POLICY must be UPLINE or SURPLUS.']]),
                default => $value,
            };
            $this->pdo->prepare('UPDATE system_setting SET SettingValue = ?, UpdatedBy = ? WHERE Id = ?')->execute([$value, $admin->adminUserId, $s['Id']]);
            $this->audit->log('ADMIN', $admin->adminUserId, 'SETTING_UPDATED', 'system_setting', (int) $s['Id'],
                ['SettingKey' => $key, 'SettingValue' => $s['SettingValue']], ['SettingKey' => $key, 'SettingValue' => $value], $ip, $ua);
            $r = $this->pdo->prepare('SELECT s.*, a.FullName AS UpdatedByName FROM system_setting s LEFT JOIN admin_user a ON a.Id = s.UpdatedBy WHERE s.Id = ?');
            $r->execute([$s['Id']]);
            return $r->fetch();
        }));
    }

    /** @param array<string,mixed> $s @return array<string,mixed> */
    private function view(array $s): array
    {
        return ['SettingKey' => $s['SettingKey'], 'SettingValue' => $s['SettingValue'], 'Description' => $s['Description'],
            'Locked' => in_array($s['SettingKey'], self::LOCKED, true), 'UpdatedBy' => $s['UpdatedByName'],
            'UpdatedAt' => DbTime::iso($s['UpdatedAt'])];
    }
}
