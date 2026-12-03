<?php
declare(strict_types=1);

/**
 * Router for the PHP built-in server (`composer serve`).
 *
 * Without a router, `php -S` treats any URL ending in a file extension (/api/docs/swagger-init.js,
 * /api/docs/openapi.yaml) as a static file and answers 404 without reaching public/index.php.
 * This sends every request to the front controller, except real non-PHP files that exist in public/.
 * Development only: lives outside public/ and refuses to run under any other SAPI.
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$public = (string) realpath(dirname(__DIR__) . '/public');
$path = rawurldecode((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'));
$file = realpath($public . $path);

if ($file !== false && is_file($file) && str_starts_with($file, $public . DIRECTORY_SEPARATOR)
    && strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'php') {
    return false; // let the built-in server send the static file
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $public . DIRECTORY_SEPARATOR . 'index.php';
require $_SERVER['SCRIPT_FILENAME'];
