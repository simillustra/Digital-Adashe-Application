<?php
declare(strict_types=1);

/**
 * Phase 3B — expire PENDING pay-in intents past their ExpiresAt (Payments PRD §3.3).
 * Run from cron every few minutes:  composer payments:expire
 * An expired intent never creates a Board Contribution; a provider SUCCESS that was paid before ExpiresAt
 * still settles it later (see PaymentService).
 */

use Adashe\Http\Application;
use Adashe\Infrastructure\Config\Config;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new Application(Config::fromEnvironment(dirname(__DIR__) . '/.env'));
$n = $app->payments->expirePending();
fwrite(STDOUT, sprintf("[%s] expired %d payment intent(s)\n", gmdate('c'), $n));
