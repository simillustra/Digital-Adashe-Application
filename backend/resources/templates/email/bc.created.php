<?php
/**
 * bc.created — Board Contribution activated (API-First PRD §2.6).
 * Data: FullName, ReferralCode, BoardName, CycleNumber, ContributionAmount (pre-formatted, e.g. ₦5,000.00)
 * @var array<string,mixed> $data
 * @var callable(mixed):string $e
 */
?>
<p style="font-size:16px;margin:0 0 16px;">Dear <?= $e($data['FullName']) ?>,</p>
<p style="margin:0 0 16px;">Your Board Contribution of <strong><?= $e($data['ContributionAmount']) ?></strong> has been received and is now active.</p>
<table cellpadding="0" cellspacing="0" role="presentation" style="width:100%;background:#E8F5E9;border-radius:4px;margin:0 0 16px;">
  <tr><td style="padding:12px;">
    Board: <strong><?= $e($data['BoardName']) ?></strong><br>
    Cycle: <strong><?= $e($data['CycleNumber']) ?></strong><br>
    Your referral code: <strong style="font-family:monospace;font-size:16px;"><?= $e($data['ReferralCode']) ?></strong>
  </td></tr>
</table>
<p style="margin:0 0 16px;">Share your referral code with people who want to join. Referrals are optional.</p>
<p style="margin:0;color:#666666;font-size:13px;">If you did not make this contribution, please contact the cooperative office.</p>
