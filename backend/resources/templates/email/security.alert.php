<?php
/**
 * security.alert — critical security incident, to staff security contacts only (API-First PRD §2.6).
 * Data: Title, Category, Severity, Description, ReportedBy (nullable), IncidentUuid
 * @var array<string,mixed> $data
 * @var callable(mixed):string $e
 */
?>
<p style="font-size:16px;margin:0 0 16px;color:#C62828;"><strong>Critical security incident reported</strong></p>
<table cellpadding="0" cellspacing="0" role="presentation" style="width:100%;background:#FFEBEE;border-radius:4px;margin:0 0 16px;">
  <tr><td style="padding:12px;">
    Title: <strong><?= $e($data['Title']) ?></strong><br>
    Category: <?= $e($data['Category']) ?> · Severity: <strong><?= $e($data['Severity']) ?></strong><br>
    Reported by: <?= $e($data['ReportedBy'] ?? 'unknown') ?><br>
    Reference: <span style="font-family:monospace;"><?= $e($data['IncidentUuid']) ?></span>
  </td></tr>
</table>
<p style="margin:0 0 16px;white-space:pre-wrap;"><?= $e($data['Description']) ?></p>
<p style="margin:0;color:#666666;font-size:13px;">Open the Admin Console → Security → Incidents to assign and track it. Do not forward this email outside the security committee.</p>
