<?php
/**
 * auth.password_reset — password reset token issued (API-First PRD §2.6).
 * Data: FullName, ResetUrl, ExpiresInMinutes
 * @var array<string,mixed> $data
 * @var callable(mixed):string $e
 */
?>
<p style="font-size:16px;margin:0 0 16px;">Dear <?= $e($data['FullName']) ?>,</p>
<p style="margin:0 0 16px;">We received a request to reset the password for your Digital Adashe account.</p>
<p style="margin:0 0 24px;text-align:center;">
  <a href="<?= $e($data['ResetUrl']) ?>" style="display:inline-block;background:#0B6E4F;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:4px;font-weight:bold;">Reset my password</a>
</p>
<p style="margin:0 0 16px;font-size:13px;">This link can be used once and expires in <?= $e($data['ExpiresInMinutes']) ?> minutes. If the button does not work, copy this address into your browser:</p>
<p style="margin:0 0 16px;font-size:12px;word-break:break-all;color:#0B6E4F;"><?= $e($data['ResetUrl']) ?></p>
<p style="margin:0;color:#666666;font-size:13px;">If you did not request this, you can ignore this email — your password will not change.</p>
