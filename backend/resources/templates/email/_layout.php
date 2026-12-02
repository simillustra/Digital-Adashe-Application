<?php
/**
 * Shared inline-CSS email shell (Backend API-First PRD §2.5).
 * @var array<string,mixed> $data   $data['__body'] is the already-rendered inner template (trusted HTML).
 * @var callable(mixed):string $e    HTML escaper
 */
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $e($data['Subject'] ?? 'Digital Adashe') ?></title>
</head>
<body style="margin:0;padding:0;background:#f5f5f5;font-family:Arial,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="background:#f5f5f5;padding:24px 0;">
  <tr><td align="center">
    <table width="600" cellpadding="0" cellspacing="0" role="presentation" style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;overflow:hidden;">
      <tr><td style="background:#0B6E4F;padding:20px;text-align:center;">
        <h1 style="color:#ffffff;margin:0;font-size:22px;">Digital Adashe</h1>
      </td></tr>
      <tr><td style="padding:32px 24px;color:#1A1A2E;font-size:15px;line-height:1.6;">
<?= $data['__body'] ?>
      </td></tr>
      <tr><td style="background:#f0f0f0;padding:12px;text-align:center;font-size:12px;color:#666666;">
        &copy; Digital Adashe Cooperative
      </td></tr>
    </table>
  </td></tr>
</table>
</body>
</html>
