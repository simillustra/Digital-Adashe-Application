<?php
declare(strict_types=1);

namespace Adashe\Application\Payment;

use Adashe\Domain\Payment\Money;
use PDO;

/**
 * Payments PRD §3.1 + §5: TotalDue = BaseContributionAmount (5000) + ProcessingFee, where
 *   ProcessingFee = CONTRIBUTION_PROCESSING_FEE_FIXED + CONTRIBUTION_PROCESSING_FEE_PERCENT % of 5000
 * (rounded half-up to the kobo). When CONTRIBUTION_FEE_ABSORBED is true the cooperative absorbs the fee:
 * the member pays 5000 and every breakdown line says BorneBy = COOPERATIVE.
 *
 * Settings are read on every quote, so an admin change (PATCH /admin/settings/{key}) applies to the next
 * quote/initiate at once. An intent keeps the amounts it was created with.
 */
final class ContributionQuoteService
{
    public const BASE_AMOUNT = '5000.00';   // PRD: contribution is always 5000 (system_setting CONTRIBUTION_AMOUNT, locked)

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array{BaseAmount:string,FeeAmount:string,TotalAmount:string,Currency:string,FeeAbsorbed:bool,
     *               FeeBreakdown:list<array{Code:string,Label:string,Rate:?string,Amount:string,BorneBy:string}>}
     */
    public function contributionQuote(): array
    {
        $s = $this->settings();
        $fixed = self::money($s['CONTRIBUTION_PROCESSING_FEE_FIXED'] ?? '0');
        $percent = self::percent($s['CONTRIBUTION_PROCESSING_FEE_PERCENT'] ?? '0');
        $absorbed = in_array(strtolower(trim($s['CONTRIBUTION_FEE_ABSORBED'] ?? 'false')), ['1', 'true', 'yes', 'on'], true);
        $pctAmount = Money::percentOf(self::BASE_AMOUNT, $percent);
        $borneBy = $absorbed ? 'COOPERATIVE' : 'MEMBER';

        $breakdown = [
            ['Code' => 'CONTRIBUTION_PROCESSING_FEE_FIXED', 'Label' => 'Processing fee (fixed)', 'Rate' => null,
             'Amount' => $fixed, 'BorneBy' => $borneBy],
            ['Code' => 'CONTRIBUTION_PROCESSING_FEE_PERCENT', 'Label' => 'Processing fee (' . self::trimZeros($percent) . '% of ' . self::BASE_AMOUNT . ')',
             'Rate' => $percent, 'Amount' => $pctAmount, 'BorneBy' => $borneBy],
        ];
        $fee = $absorbed ? '0.00' : Money::add($fixed, $pctAmount);
        return [
            'BaseAmount' => self::BASE_AMOUNT,
            'FeeAmount' => $fee,
            'TotalAmount' => Money::add(self::BASE_AMOUNT, $fee),
            'Currency' => 'NGN',
            'FeeAbsorbed' => $absorbed,
            'FeeBreakdown' => $breakdown,
        ];
    }

    public function intentTtlMinutes(): int
    {
        $v = trim($this->settings()['PAYMENT_INTENT_TTL_MINUTES'] ?? '30');
        return ctype_digit($v) && (int) $v >= 1 && (int) $v <= 1440 ? (int) $v : 30;
    }

    /** @return array<string,string> */
    private function settings(): array
    {
        $rows = $this->pdo->query("SELECT SettingKey, SettingValue FROM system_setting WHERE SettingKey IN
            ('CONTRIBUTION_PROCESSING_FEE_FIXED','CONTRIBUTION_PROCESSING_FEE_PERCENT','CONTRIBUTION_FEE_ABSORBED','PAYMENT_INTENT_TTL_MINUTES')")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        return array_map('strval', $rows);
    }

    private static function money(string $v): string
    {
        $v = trim($v);
        return preg_match('/^\d{1,9}(\.\d{1,2})?$/', $v) ? Money::fromMinor(Money::toMinor($v)) : '0.00';
    }

    private static function percent(string $v): string
    {
        $v = trim($v);
        return preg_match('/^(100(\.0{1,4})?|\d{1,2}(\.\d{1,4})?)$/', $v) ? $v : '0';
    }

    private static function trimZeros(string $v): string
    {
        return str_contains($v, '.') ? rtrim(rtrim($v, '0'), '.') : $v;
    }
}
