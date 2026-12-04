<?php
/**
 * payment.received — contribution pay-in confirmed by the provider (Payments PRD §3.2 step 7, §9).
 * Data: FullName, Amount (pre-formatted, e.g. ₦5,075.00), Provider, Reference
 * @var array<string,mixed> $data
 * @var callable(mixed):string $e
 */
?>
<p style="font-size:16px;margin:0 0 16px;">Dear <?= $e($data['FullName']) ?>,</p>
<p style="margin:0 0 16px;">We have received your contribution payment of <strong><?= $e($data['Amount']) ?></strong>.</p>
<table cellpadding="0" cellspacing="0" role="presentation" style="width:100%;background:#E8F5E9;border-radius:4px;margin:0 0 16px;">
  <tr><td style="padding:12px;">
    Paid via: <strong><?= $e($data['Provider']) ?></strong><br>
    Reference: <strong style="font-family:monospace;"><?= $e($data['Reference']) ?></strong>
  </td></tr>
</table>
<p style="margin:0 0 16px;">Your Board Contribution is being activated. You will get a separate email when it is active.</p>
<p style="margin:0;color:#666666;font-size:13px;">If you did not make this payment, please contact the cooperative office.</p>
