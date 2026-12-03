<?php
declare(strict_types=1);

/**
 * Front controller — Digital Adashe API (/api/v1).
 *   Dev:     composer serve   (php -S localhost:8080 -t public bin/dev-router.php)
 *   Laragon: point a virtual host's document root at backend/public
 */

use Adashe\Http\Application;
use Adashe\Http\ServerRequestFactory;
use Adashe\Infrastructure\Config\Config;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $app = new Application(Config::fromEnvironment(dirname(__DIR__) . '/.env'));
} catch (Throwable $e) {
    // Bootstrap failure (missing/unsafe config, DB down): no internals in the body.
    error_log('[adashe] bootstrap failed: ' . $e::class . ': ' . $e->getMessage());
    header_remove('X-Powered-By');
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"error":{"code":"SERVICE_UNAVAILABLE","message":"Service temporarily unavailable.","details":{}}}';
    exit;
}

ServerRequestFactory::emit($app->handle(ServerRequestFactory::fromGlobals()));

// Send the response to the client first, then run queued jobs (emails).
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}
$app->runDeferredJobs();
