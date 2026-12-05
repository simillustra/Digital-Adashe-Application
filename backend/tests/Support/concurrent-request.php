<?php
declare(strict_types=1);

/**
 * Worker for PlacementConcurrencyTest: ONE API request in its OWN PHP process with its OWN database connection,
 * fired at an agreed instant so that several workers hit the API at the same time (real concurrency — the in-process
 * ApiTestCase can only run requests one after the other).
 *
 *   php concurrent-request.php <startAtMicrotime> <base64 JSON {method, path, body, headers}>
 *
 * Prints one JSON line: {"status": …, "body": …, "error": …, "started": …, "finished": …}. Boots the API exactly like ApiTestCase
 * (TestConfig, sync queue, DB_TEST_* database, captured mail).
 */

use Adashe\Http\Application;
use Adashe\Infrastructure\Clock\SystemClock;
use Adashe\Infrastructure\Database\ConnectionFactory;
use Adashe\Infrastructure\RateLimit\InMemoryRateLimiter;
use Adashe\Tests\Support\TestConfig;
use Nyholm\Psr7\Factory\Psr17Factory;

require __DIR__ . '/../bootstrap.php';

[$startAt, $payload] = [(float) ($argv[1] ?? 0), json_decode(base64_decode($argv[2] ?? ''), true)];
$errors = [];
try {
    $config = TestConfig::make();
    $pdo = ConnectionFactory::create($config, 'DB_TEST_');
    $clock = new SystemClock();
    $app = new Application($config, [
        'pdo' => $pdo,
        'clock' => $clock,
        'queue' => 'sync',
        'rate_limiter' => new InMemoryRateLimiter($clock),
        'error_logger' => function (string $line) use (&$errors): void { $errors[] = $line; },
        'mail_transport' => fn() => true,
    ]);
    $f = new Psr17Factory();
    $request = $f->createServerRequest($payload['method'], 'http://localhost' . $payload['path'], ['REMOTE_ADDR' => '203.0.113.' . random_int(1, 254)])
        ->withHeader('Accept', 'application/json')
        ->withHeader('Content-Type', 'application/json')
        ->withBody($f->createStream(json_encode($payload['body'] ?? new stdClass())));
    foreach ($payload['headers'] ?? [] as $k => $v) {
        $request = $request->withHeader($k, $v);
    }
    // everything is booted and connected: wait for the agreed instant, then fire
    while (($wait = $startAt - microtime(true)) > 0) {
        usleep((int) min($wait * 1e6, 20_000));
    }
    $t0 = microtime(true);
    $response = $app->handle($request);
    $t1 = microtime(true);
    echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true), 'error' => $errors,
        'started' => $t0, 'finished' => $t1]), "\n";
} catch (Throwable $e) {
    echo json_encode(['status' => 0, 'body' => null, 'error' => array_merge($errors, [get_class($e) . ': ' . $e->getMessage()])]), "\n";
}
