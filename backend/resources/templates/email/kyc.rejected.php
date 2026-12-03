<?php
/**
 * kyc.rejected — KYC rejected with reason (API-First PRD §2.6, REQ-API-ADM-KYC-01).
 * Data: FullName, Reason
 * @var array<string,mixed> $data
 * @var callable(mixed):string $e
 */
?>
<p style="font-size:16px;margin:0 0 16px;">Dear <?= $e($data['FullName']) ?>,</p>
<p style="margin:0 0 16px;">We could not verify your identity yet.</p>
<p style="background:#FFEBEE;padding:12px;border-radius:4px;margin:0 0 16px;color:#C62828;">
  Reason: <strong><?= $e($data['Reason']) ?></strong>
</p>
<p style="margin:0 0 16px;">Please update your details or visit the cooperative office with valid identification, and an Identity Officer will review it again.</p>
<p style="margin:0;color:#666666;font-size:13px;">If you have questions, reply to this email or contact the cooperative office.</p>
