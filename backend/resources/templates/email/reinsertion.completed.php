<?php
/**
 * reinsertion.completed — L9 completed and new Bronze BC created (API-First PRD §2.6; REQ-RI-001..004).
 * Data: FullName, GrossPayout (375000), ReinsertionFee (5000), NetPayout (370000), NewCycleNumber, NewReferralCode
 * @var array<string,mixed> $data
 * @var callable(mixed):string $e
 */
$m = static fn($v) => '₦' . number_format((float) $v, 2);
?>
<p style="font-size:16px;margin:0 0 16px;">Dear <?= $e($data['FullName']) ?>,</p>
<p style="margin:0 0 16px;">Congratulations! Your Board Contribution has completed <strong>Platinum-1</strong>.</p>
<table cellpadding="0" cellspacing="0" role="presentation" style="width:100%;background:#E8F5E9;border-radius:4px;margin:0 0 16px;">
  <tr><td style="padding:12px;">
    Platinum-1 payout: <?= $e($m($data['GrossPayout'])) ?><br>
    Reinsertion fee: − <?= $e($m($data['ReinsertionFee'])) ?><br>
    <strong>Credited to your wallet: <?= $e($m($data['NetPayout'])) ?></strong>
  </td></tr>
</table>
<p style="margin:0 0 16px;">The reinsertion fee has been used as the contribution for a new Bronze-3 Board Contribution (cycle <?= $e($data['NewCycleNumber']) ?>). Your new referral code is <strong style="font-family:monospace;"><?= $e($data['NewReferralCode']) ?></strong>.</p>
<p style="margin:0;color:#666666;font-size:13px;">Your referral eligibility carries over to the new cycle.</p>
