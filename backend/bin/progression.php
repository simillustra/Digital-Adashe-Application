<?php
declare(strict_types=1);

/**
 * Phase 4 — progression sweep (recovery / scheduled run).
 *
 *   php bin/progression.php
 *
 * Normally the engine runs as BoardProgressionJob right after each placement.
 * This sweep re-evaluates every ACTIVE Board Contribution that is eligible for
 * its next level or sits at L9 (e.g. after a crash), using the same
 * ProgressionService → sp_AdvanceBoardLevel / CommissionService / ReinsertionService. It also resolves
 * commission postings left PENDING_FALLBACK and places reinsertion BCs left unplaced. Idempotent.
 */

use Adashe\Http\Application;
use Adashe\Infrastructure\Config\Config;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new Application(Config::fromEnvironment(dirname(__DIR__) . '/.env'), ['queue' => 'sync']);
$t = microtime(true);
$stats = $app->progression->sweep();
printf("evaluated=%d advanced=%d reinserted=%d commissions_resolved=%d reinsertions_placed=%d (%.2fs)\n", $stats['evaluated'],
    $stats['advanced'], $stats['reinserted'], $stats['commissions_resolved'], $stats['reinsertions_placed'], microtime(true) - $t);
