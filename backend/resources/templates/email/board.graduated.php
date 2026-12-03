<?php
/**
 * board.graduated — BC advanced to a new level (API-First PRD §2.5 / §2.6 / §5.2).
 * Data: FullName, BoardName, Level, PayoutAmount (float, net; 0 when none — e.g. L2 without referral), ReferralCode
 * @var array<string,mixed> $data
 * @var callable(mixed):string $e
 */
$payout = (float) $data['PayoutAmount'];
?>
<p style="font-size:16px;margin:0 0 16px;">Dear <?= $e($data['FullName']) ?>,</p>
<p style="margin:0 0 16px;">Congratulations! Your Board Contribution <strong style="font-family:monospace;"><?= $e($data['ReferralCode']) ?></strong> has advanced to <strong><?= $e($data['BoardName']) ?></strong> (<?= $e($data['Level']) ?>).</p>
<?php if ($payout > 0): ?>
<p style="background:#E8F5E9;padding:12px;border-radius:4px;margin:0 0 16px;">
  Payout: <strong>₦<?= $e(number_format($payout, 2)) ?></strong><br>
  <span style="font-size:13px;color:#666666;">It will be credited to your wallet after the weekly payout run.</span>
</p>
<?php endif; ?>
<p style="margin:0;color:#666666;font-size:13px;">You can follow your progress in the Digital Adashe app.</p>
