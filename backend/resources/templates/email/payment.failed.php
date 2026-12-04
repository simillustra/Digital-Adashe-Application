<?php
/**
 * payment.failed — the provider reported the contribution pay-in failed (Payments PRD §9).
 * Data: FullName, Amount (pre-formatted), Reason
 * @var array<string,mixed> $data
 * @var callable(mixed):string $e
 */
?>
<p style="font-size:16px;margin:0 0 16px;">Dear <?= $e($data['FullName']) ?>,</p>
<p style="margin:0 0 16px;">Your contribution payment of <strong><?= $e($data['Amount']) ?></strong> did not go through.</p>
<p style="margin:0 0 16px;"><?= $e($data['Reason']) ?> No Board Contribution was created and nothing was charged by the cooperative.</p>
<p style="margin:0;color:#666666;font-size:13px;">You can start a new payment from the app at any time.</p>
