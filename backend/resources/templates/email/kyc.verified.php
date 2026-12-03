<?php
/**
 * kyc.verified — Identity Officer approves KYC (API-First PRD §2.6, REQ-API-ADM-KYC-01).
 * Data: FullName
 * @var array<string,mixed> $data
 * @var callable(mixed):string $e
 */
?>
<p style="font-size:16px;margin:0 0 16px;">Dear <?= $e($data['FullName']) ?>,</p>
<p style="margin:0 0 16px;">Good news: your identity has been <strong>verified</strong>.</p>
<p style="background:#E8F5E9;padding:12px;border-radius:4px;margin:0 0 16px;">
  KYC status: <strong>VERIFIED</strong>
</p>
<p style="margin:0 0 16px;">You can now create a Board Contribution in the Digital Adashe app.</p>
<p style="margin:0;color:#666666;font-size:13px;">If you did not expect this message, please contact the cooperative office.</p>
