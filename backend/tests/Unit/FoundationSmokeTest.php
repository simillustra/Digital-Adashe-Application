<?php
declare(strict_types=1);

namespace Adashe\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Phase 0 — Foundation smoke tests.
 *
 * Turns the Phase 0 checklist in PROGRESS.md into automated checks:
 * monorepo layout, backend layers, PHP version / extensions, .env.example keys,
 * no real secrets, and .gitignore protection. No business logic.
 *
 * Runs without a database. PHPUnit 9.6 and 11 compatible.
 */
final class FoundationSmokeTest extends TestCase
{
    private const BACKEND = __DIR__ . '/../..';
    private const REPO = __DIR__ . '/../../..';

    public function testPhpVersionIsAtLeast83(): void
    {
        $this->assertTrue(
            version_compare(PHP_VERSION, '8.2.0', '>='),
            'PHP 8.2+ required, running ' . PHP_VERSION
        );
    }

    public function testRequiredExtensionsAreLoaded(): void
    {
        foreach (['pdo_mysql', 'mbstring', 'json'] as $ext) {
            $this->assertTrue(extension_loaded($ext), "PHP extension $ext is not loaded");
        }
    }

    public function testMonorepoFoldersExist(): void
    {
        foreach (['backend', 'docs', 'admin-web', 'member-web', 'mobile'] as $dir) {
            $this->assertDirectoryExists(self::REPO . "/$dir");
        }
    }

    public function testBackendSourceLayersExist(): void
    {
        foreach (['Domain', 'Application', 'Infrastructure', 'Http', 'Notifications'] as $layer) {
            $this->assertDirectoryExists(self::BACKEND . "/src/$layer");
        }
    }

    public function testTestSuiteFoldersExist(): void
    {
        $this->assertDirectoryExists(self::BACKEND . '/tests/Unit');
        $this->assertDirectoryExists(self::BACKEND . '/tests/Integration');
        $this->assertFileExists(self::BACKEND . '/phpunit.xml');
    }

    public function testComposerRequiresPhp83(): void
    {
        $composer = json_decode((string) file_get_contents(self::BACKEND . '/composer.json'), true);
        $this->assertIsArray($composer);
        $this->assertSame('^8.2', $composer['require']['php'] ?? null);
        $this->assertSame('Adashe\\', array_key_first($composer['autoload']['psr-4'] ?? []));
    }

    public function testEnvExampleDeclaresRequiredKeys(): void
    {
        $env = $this->parseEnv(self::BACKEND . '/.env.example');
        $required = [
            'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
            'REDIS_HOST', 'REDIS_PORT',
            'JWT_SECRET', 'JWT_ACCESS_TTL', 'JWT_REFRESH_TTL',
            'MAIL_FROM', 'MAIL_FROM_NAME',
        ];
        foreach ($required as $key) {
            $this->assertArrayHasKey($key, $env, ".env.example is missing $key");
        }
        // Global rule: JWT access ~15m, refresh ~30d
        $this->assertSame('900', $env['JWT_ACCESS_TTL']);
        $this->assertSame('2592000', $env['JWT_REFRESH_TTL']);
    }

    public function testEnvExampleHoldsNoRealSecrets(): void
    {
        $env = $this->parseEnv(self::BACKEND . '/.env.example');
        $this->assertSame('', $env['DB_PASSWORD'], 'DB_PASSWORD must be empty in .env.example');
        $this->assertStringStartsWith('change-me', $env['JWT_SECRET'], 'JWT_SECRET must be a placeholder');
        foreach ($env as $key => $value) {
            if (preg_match('/(PASSWORD|SECRET|TOKEN|KEY)$/', $key) && $key !== 'JWT_SECRET') {
                $this->assertSame('', $value, "$key must be empty in .env.example");
            }
        }
    }

    public function testGitignoreProtectsSecretsAndDependencies(): void
    {
        $lines = array_map('trim', file(self::REPO . '/.gitignore', FILE_IGNORE_NEW_LINES));
        foreach (['.env', '**/.env', 'backend/vendor/', 'backend/.phpunit.cache/'] as $pattern) {
            $this->assertContains($pattern, $lines, ".gitignore must contain $pattern");
        }
    }

    /** @return array<string,string> */
    private function parseEnv(string $file): array
    {
        $this->assertFileExists($file);
        $out = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $line, 2));
            $out[$k] = trim($v, "\"'");
        }
        return $out;
    }
}
