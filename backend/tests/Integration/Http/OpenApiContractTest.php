<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Application\Admin\Permissions;
use Adashe\Tests\Support\ApiTestCase;

/**
 * Phase 5 — openapi.yaml is THE contract (frozen at api-v1.0, additive changes only).
 *  1. every /api/v1 route is documented, and every documented operation is routed (both directions);
 *  2. every admin route's operation names the permission it requires, and admin operations use AdminBearerAuth;
 *  3. the file is served at /api/docs/openapi.yaml and Swagger UI at /api/docs (dev only).
 */
final class OpenApiContractTest extends ApiTestCase
{
    private const FILE = __DIR__ . '/../../../openapi/openapi.yaml';

    /** @return array<string,string> "METHOD /path" => operation text block */
    private static function operations(): array
    {
        $ops = [];
        $path = null;
        $key = null;
        foreach (file(self::FILE, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('#^  (/api/\S+):$#', $line, $m)) {
                $path = $m[1];
                $key = null;
            } elseif (preg_match('#^\S#', $line)) {
                $path = $key = null;   // left the paths: block
            } elseif ($path !== null && preg_match('#^    (get|post|put|patch|delete):#', $line, $m)) {
                $key = strtoupper($m[1]) . ' ' . $path;
                $ops[$key] = '';
            } elseif ($key !== null) {
                $ops[$key] .= $line . "\n";
            }
        }
        return $ops;
    }

    public function testEveryApiRouteIsDocumentedAndEveryOperationIsRouted(): void
    {
        $documented = array_keys(self::operations());
        $routed = [];
        foreach ($this->app->router->routeList() as $r) {
            if (str_starts_with($r['path'], '/api/v1/')) {
                $routed[] = $r['method'] . ' ' . preg_replace('#\{(\w+):(?:[^{}]|\{\d+(?:,\d*)?\})+\}#', '{$1}', $r['path']);
            }
        }
        sort($documented);
        sort($routed);
        $this->assertSame($routed, $documented);
        $this->assertCount(72, $routed, '7 auth + 4 board-contribution + 39 admin + 2 health (api-v1.0) + 15 member (Phase 7, additive)'
            . ' + 5 payments (Phase 3B, additive)');
    }

    /** api-v1.0 is frozen: additive changes only. Every operation listed at the freeze must still be documented and routed. */
    public function testEveryApiV1OperationIsStillPresent(): void
    {
        $frozen = array_values(array_filter(array_map('trim', file(__DIR__ . '/../../../openapi/api-v1.0.operations.txt')),
            fn(string $l) => $l !== '' && !str_starts_with($l, '#')));
        $this->assertCount(52, $frozen);
        $documented = array_keys(self::operations());
        foreach ($frozen as $op) {
            $this->assertContains($op, $documented, "$op was removed — api-v1.0 is frozen (additive changes only)");
        }
        // every route added after the freeze is a member route (BearerAuth), never public — except the Phase 3B
        // provider webhook, whose authentication is the provider signature (documented with `security: []`).
        $publicByDesign = ['POST /api/v1/webhooks/payin/{provider}'];
        $ops = self::operations();
        foreach ($publicByDesign as $op) {
            $this->assertStringContainsString('security: []', $ops[$op] ?? '', "$op must be documented as public");
        }
        foreach ($this->app->router->routeList() as $r) {
            $key = $r['method'] . ' ' . preg_replace('#\{(\w+):(?:[^{}]|\{\d+(?:,\d*)?\})+\}#', '{$1}', $r['path']);
            if (!in_array($key, $frozen, true) && !in_array($key, $publicByDesign, true) && str_starts_with($r['path'], '/api/v1/')) {
                $this->assertSame('member', $r['auth'], "$key must require a member token");
            }
        }
    }

    public function testEveryAdminOperationDocumentsItsPermissionAndAdminSecurity(): void
    {
        $ops = self::operations();
        foreach ($this->app->router->routeList() as $r) {
            if ($r['auth'] !== 'admin') {
                continue;
            }
            $key = $r['method'] . ' ' . preg_replace('#\{(\w+):(?:[^{}]|\{\d+(?:,\d*)?\})+\}#', '{$1}', $r['path']);
            $this->assertArrayHasKey($key, $ops);
            $this->assertStringContainsString('AdminBearerAuth', $ops[$key], "$key must use AdminBearerAuth");
            if ($r['permission'] !== null) {
                $this->assertStringContainsString('`' . $r['permission'] . '`', $ops[$key], "$key must name its permission");
            }
        }
        // the Permission enum in the contract is exactly the server's permission set
        $yaml = (string) file_get_contents(self::FILE);
        foreach (array_keys(Permissions::MAP) as $p) {
            $this->assertStringContainsString($p, $yaml);
        }
    }

    public function testSwaggerUiAndContractAreServedInDev(): void
    {
        $ui = $this->call('GET', '/api/docs');
        $this->assertSame(200, $ui['status']);
        $html = (string) $ui['response']->getBody();
        $this->assertStringContainsString('swagger-ui-bundle.js', $html);
        $this->assertMatchesRegularExpression('/integrity="sha384-[A-Za-z0-9+\/=]{64}"/', $html, 'CDN assets are SRI-pinned');
        $this->assertStringNotContainsString('<script>', $html, 'no inline script (CSP)');
        $csp = $ui['response']->getHeaderLine('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self' https://cdn.jsdelivr.net", $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);

        $spec = $this->call('GET', '/api/docs/openapi.yaml');
        $this->assertSame(200, $spec['status']);
        $this->assertStringStartsWith('application/yaml', $spec['response']->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('openapi: 3.1.0', (string) $spec['response']->getBody());
        $this->assertSame(200, $this->call('GET', '/api/docs/swagger-init.js')['status']);

        // API responses keep the strict API policy
        $this->assertSame("default-src 'none'; frame-ancestors 'none'",
            $this->call('GET', '/api/v1/health')['response']->getHeaderLine('Content-Security-Policy'));
    }

    public function testDocsAreHiddenInProduction(): void
    {
        $this->boot(null, 'sync', ['APP_ENV' => 'production', 'DOCS_ENABLED' => 'false']);
        $this->assertSame(404, $this->call('GET', '/api/docs')['status']);
        $this->assertSame(404, $this->call('GET', '/api/docs/openapi.yaml')['status']);
    }
}
