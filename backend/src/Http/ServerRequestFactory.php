<?php
declare(strict_types=1);

namespace Adashe\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Minimal PSR-7 bridge for the PHP SAPI (avoids an extra dependency). */
final class ServerRequestFactory
{
    public static function fromGlobals(): ServerRequestInterface
    {
        $f = new Psr17Factory();
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $uri = ($https ? 'https' : 'http') . '://' . $host . (string) ($_SERVER['REQUEST_URI'] ?? '/');

        $request = $f->createServerRequest($method, $uri, $_SERVER);
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                $name = str_replace('_', '-', substr((string) $key, 5));
                $request = $request->withHeader($name, (string) $value);
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $request = $request->withHeader(str_replace('_', '-', (string) $key), (string) $value);
            }
        }
        // Apache/CGI may hide the Authorization header from HTTP_*.
        if (!$request->hasHeader('Authorization') && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $request = $request->withHeader('Authorization', (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        }

        return $request
            ->withQueryParams($_GET)
            ->withBody($f->createStreamFromFile('php://input', 'r'));
    }

    public static function emit(ResponseInterface $response): void
    {
        if (!headers_sent()) {
            header_remove('X-Powered-By');
            http_response_code($response->getStatusCode());
            foreach ($response->getHeaders() as $name => $values) {
                foreach ($values as $i => $value) {
                    header($name . ': ' . $value, $i === 0);
                }
            }
        }
        echo (string) $response->getBody();
    }
}
