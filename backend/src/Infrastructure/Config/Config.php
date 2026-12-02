<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Config;

use RuntimeException;

/**
 * Typed, read-only view over environment variables (12-factor).
 * Secrets only ever come from the environment / backend/.env — never the repo.
 */
final class Config
{
    /** @param array<string,string> $values */
    private function __construct(private readonly array $values)
    {
    }

    public static function fromEnvironment(?string $envFile = null): self
    {
        if ($envFile !== null) {
            self::loadEnvFile($envFile);
        }
        $values = [];
        foreach (getenv() as $k => $v) {
            $values[(string) $k] = (string) $v;
        }
        $config = new self($values);
        $config->assertSafe();
        return $config;
    }

    /** @param array<string,string> $values */
    public static function fromArray(array $values): self
    {
        $config = new self($values);
        $config->assertSafe();
        return $config;
    }

    /** @param array<string,string> $overrides */
    public function with(array $overrides): self
    {
        $config = new self(array_merge($this->values, $overrides));
        $config->assertSafe();
        return $config;
    }

    public function string(string $key, ?string $default = null): string
    {
        $v = $this->values[$key] ?? null;
        if ($v === null || $v === '') {
            if ($default === null) {
                throw new RuntimeException("Missing required configuration: $key");
            }
            return $default;
        }
        return $v;
    }

    /** Like string(), but an empty value is valid (e.g. a local DB password). */
    public function optional(string $key, string $default = ''): string
    {
        return $this->values[$key] ?? $default;
    }

    public function int(string $key, int $default): int
    {
        $v = $this->values[$key] ?? '';
        return $v === '' ? $default : (int) $v;
    }

    public function bool(string $key, bool $default): bool
    {
        $v = strtolower($this->values[$key] ?? '');
        if ($v === '') {
            return $default;
        }
        return in_array($v, ['1', 'true', 'yes', 'on'], true);
    }

    public function env(): string
    {
        return $this->string('APP_ENV', 'production');
    }

    public function isProduction(): bool
    {
        return !in_array($this->env(), ['local', 'testing'], true);
    }

    /** Refuse to boot with obviously unsafe secrets. */
    private function assertSafe(): void
    {
        $secret = $this->values['JWT_SECRET'] ?? '';
        if ($secret === '') {
            return; // checked lazily by JwtService (allows CLI tools without JWT)
        }
        if (strlen($secret) < 32) {
            throw new RuntimeException('JWT_SECRET must be at least 32 bytes (256 bits).');
        }
        if ($this->isProduction() && str_starts_with($secret, 'change-me')) {
            throw new RuntimeException('JWT_SECRET is still the .env.example placeholder.');
        }
    }

    private static function loadEnvFile(string $path): void
    {
        if (!is_file($path)) {
            return;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            if (getenv($key) === false) {   // real environment wins
                putenv("$key=$value");
            }
        }
    }
}
