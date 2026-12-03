<?php
/**
 * payout.credited — payout marked PAID / wallet credited (API-First PRD §2.6).
 * Data: FullName, Amount (float, net), Level, BoardName, IsReferralBonus (bool)
 * @var array<string,mixed> $data
 * @var callable(mixed):string $e
 */
?>
<p style="font-size:16px;margin:0 0 16px;">Dear <?= $e($data['FullName']) ?>,</p>
<p style="margin:0 0 16px;"><?= $data['IsReferralBonus'] ? 'Your referral bonus' : 'Your board payout' ?> has been credited to your Digital Adashe wallet.</p>
<p style="background:#E8F5E9;padding:12px;border-radius:4px;margin:0 0 16px;">
  Amount: <strong>₦<?= $e(number_format((float) $data['Amount'], 2)) ?></strong><br>
  Board: <strong><?= $e($data['BoardName']) ?></strong> (<?= $e($data['Level']) ?>)
</p>
<p style="margin:0;color:#666666;font-size:13px;">If you do not recognise this payment, please contact the cooperative office.</p>
