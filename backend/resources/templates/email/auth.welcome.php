<?php
/**
 * auth.welcome — Personal Identity registered (API-First PRD §2.6).
 * Data: FullName, KycStatus
 * @var array<string,mixed> $data
 * @var callable(mixed):string $e
 */
?>
<p style="font-size:16px;margin:0 0 16px;">Dear <?= $e($data['FullName']) ?>,</p>
<p style="margin:0 0 16px;">Welcome to the Digital Adashe Cooperative. Your Personal Identity has been created.</p>
<p style="background:#E8F5E9;padding:12px;border-radius:4px;margin:0 0 16px;">
  KYC status: <strong><?= $e($data['KycStatus']) ?></strong>
</p>
<p style="margin:0 0 16px;">An Identity Officer will review your identity details. You can create a Board Contribution once your KYC is verified.</p>
<p style="margin:0;color:#666666;font-size:13px;">If you did not create this account, please contact the cooperative office.</p>
