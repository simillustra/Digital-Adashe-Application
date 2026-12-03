<?php
declare(strict_types=1);

namespace Adashe\Http\Controller;

use Adashe\Http\Exception\ApiException;
use Adashe\Http\JsonResponder;
use Adashe\Infrastructure\Clock\DbTime;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Public system routes:
 *   GET /api/v1/health            — Detailed Endpoints PRD §9 ("Public. No auth required.")
 *   GET /api/docs                 — Swagger UI (dev only: 404 when APP_ENV=production unless DOCS_ENABLED=true)
 *   GET /api/docs/openapi.yaml    — the single OpenAPI 3.1 contract
 *   GET /api/docs/swagger-init.js — Swagger UI bootstrap (external file: the docs CSP allows no inline script)
 */
final class SystemController
{
    public const API_VERSION = '1.1.0';   // = openapi.yaml info.version (1.0.0 frozen at api-v1.0 + additive Phase 7 member endpoints)
    private const SWAGGER = 'https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.17.14';
    /** Subresource Integrity of the exact swagger-ui-dist@5.17.14 files (computed from the npm package). */
    private const SRI = [
        'css' => 'sha384-wxLW6kwyHktdDGr6Pv1zgm/VGJh99lfUbzSn6HNHBENZlCN7W602k9VkGdxuFvPn',
        'bundle' => 'sha384-wmyclcVGX/WhUkdkATwhaK1X1JtiNrr2EoYJ+diV3vj4v6OC5yCeSu+yW13SYJep',
        'preset' => 'sha384-2YH8WDRaj7V2OqU/trsmzSagmk/E2SutiCsGkdgoQwC9pNUJV1u/141DHB6jgs8t',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly JsonResponder $responder,
        private readonly ClockInterface $clock,
        private readonly string $queueDriver,
        private readonly string $openApiPath,
        private readonly bool $docsEnabled,
        private readonly Psr17Factory $factory = new Psr17Factory(),
    ) {
    }

    /** Raw body (not the data envelope) exactly as the PRD example; 503 when the database is unreachable. */
    public function health(ServerRequestInterface $r): ResponseInterface
    {
        try {
            $db = $this->pdo->query('SELECT 1')->fetchColumn() == 1 ? 'ok' : 'fail';
        } catch (Throwable) {
            $db = 'fail';
        }
        $ok = $db === 'ok';
        return $this->responder->json([
            'status' => $ok ? 'ok' : 'degraded',
            'checks' => [
                'database' => $db,
                'redis' => 'not_configured',          // no Redis in this deployment (queue runs in-process; PHASE5_NOTES §7)
                'queue' => $this->queueDriver === 'sync' || $this->queueDriver === 'deferred' ? 'ok' : 'unknown',
            ],
            'version' => self::API_VERSION,
            'timestamp' => DbTime::iso(DbTime::format($this->clock->now())),
        ], $ok ? 200 : 503);
    }

    public function docs(ServerRequestInterface $r): ResponseInterface
    {
        $this->guard();
        $s = self::SWAGGER;
        $sri = self::SRI;
        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Digital Adashe API v1 — Swagger UI</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" href="data:,">
<link rel="stylesheet" href="$s/swagger-ui.css" integrity="{$sri['css']}" crossorigin="anonymous">
</head>
<body>
<div id="swagger-ui"></div>
<script src="$s/swagger-ui-bundle.js" integrity="{$sri['bundle']}" crossorigin="anonymous"></script>
<script src="$s/swagger-ui-standalone-preset.js" integrity="{$sri['preset']}" crossorigin="anonymous"></script>
<script src="/api/docs/swagger-init.js"></script>
</body>
</html>
HTML;
        return $this->text($html, 'text/html; charset=utf-8');
    }

    public function swaggerInit(ServerRequestInterface $r): ResponseInterface
    {
        $this->guard();
        $js = <<<'JS'
window.addEventListener('load', function () {
  window.ui = SwaggerUIBundle({
    url: '/api/docs/openapi.yaml',
    dom_id: '#swagger-ui',
    deepLinking: true,
    persistAuthorization: false,
    presets: [SwaggerUIBundle.presets.apis, SwaggerUIStandalonePreset],
    layout: 'StandaloneLayout'
  });
});
JS;
        return $this->text($js, 'application/javascript; charset=utf-8');
    }

    public function openApi(ServerRequestInterface $r): ResponseInterface
    {
        $this->guard();
        $yaml = is_file($this->openApiPath) ? (string) file_get_contents($this->openApiPath) : throw ApiException::notFound('openapi.yaml not found.');
        return $this->text($yaml, 'application/yaml; charset=utf-8');
    }

    private function guard(): void
    {
        if (!$this->docsEnabled) {
            throw ApiException::notFound('Route not found.');
        }
    }

    private function text(string $body, string $type): ResponseInterface
    {
        return $this->factory->createResponse(200)
            ->withHeader('Content-Type', $type)
            // Docs page only: load Swagger UI from jsDelivr (SRI-pinned), call this API, nothing else.
            ->withHeader('Content-Security-Policy', "default-src 'none'; script-src 'self' https://cdn.jsdelivr.net; "
                . "style-src https://cdn.jsdelivr.net 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; "
                . "font-src https://cdn.jsdelivr.net; frame-ancestors 'none'; base-uri 'none'; form-action 'none'")
            ->withBody($this->factory->createStream($body));
    }
}
