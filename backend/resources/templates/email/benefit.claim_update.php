<?php
/**
 * benefit.claim_update — benefit claim status changes (API-First PRD §2.6; Detailed Endpoints PRD §8).
 * Data: FullName, ItemName, Quantity, Status (APPROVED|FULFILLED|REJECTED), Notes (nullable)
 * @var array<string,mixed> $data
 * @var callable(mixed):string $e
 */
$labels = ['APPROVED' => 'approved', 'FULFILLED' => 'fulfilled', 'REJECTED' => 'not approved'];
$status = (string) $data['Status'];
?>
<p style="font-size:16px;margin:0 0 16px;">Dear <?= $e($data['FullName']) ?>,</p>
<p style="margin:0 0 16px;">Your benefit claim for <strong><?= $e($data['ItemName']) ?></strong> (quantity <?= $e($data['Quantity']) ?>) has been <strong><?= $e($labels[$status] ?? $status) ?></strong>.</p>
<?php if (!empty($data['Notes'])): ?>
<p style="background:<?= $status === 'REJECTED' ? '#FFEBEE' : '#E8F5E9' ?>;padding:12px;border-radius:4px;margin:0 0 16px;">
  Note: <?= $e($data['Notes']) ?>
</p>
<?php endif; ?>
<p style="margin:0;color:#666666;font-size:13px;">You can follow your claims in the Digital Adashe app.</p>
