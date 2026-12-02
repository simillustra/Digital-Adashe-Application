<?php
declare(strict_types=1);

namespace Adashe\Notifications;

use Throwable;

/**
 * Backend API-First PRD §2.5 — templates are plain PHP files under
 * resources/templates/{type}/{key}.php that receive $data. The inner template
 * is wrapped in {type}/_layout.php so every email is a complete, inline-CSS
 * HTML document.
 *
 * Templates must escape every value with $e() (PRD REQ-SEC-05:
 * htmlspecialchars ENT_QUOTES | ENT_SUBSTITUTE, UTF-8).
 */
final class TemplateRenderer
{
    private const KEY = '/^[a-z0-9_]+(\.[a-z0-9_]+)*$/';

    public function __construct(private readonly string $templateRoot)
    {
    }

    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param array<string,mixed> $data */
    public function render(string $key, array $data, string $type = 'email'): string
    {
        if (!preg_match(self::KEY, $key) || !preg_match('/^[a-z]+$/', $type)) {
            throw new NotificationException("Invalid template key: $key");
        }
        $file = $this->templateRoot . "/$type/$key.php";
        $layout = $this->templateRoot . "/$type/_layout.php";
        if (!is_file($file)) {
            throw new NotificationException("Template not found: $type/$key");
        }

        $body = $this->include($file, $data);
        return is_file($layout) ? $this->include($layout, $data + ['__body' => $body]) : $body;
    }

    /** @param array<string,mixed> $data */
    private function include(string $file, array $data): string
    {
        $e = [self::class, 'escape'];
        $level = ob_get_level();
        ob_start();
        // Any warning/notice (e.g. a missing $data key) aborts the render instead of
        // silently sending "Dear ," — independent of php.ini or the test runner.
        set_error_handler(static function (int $severity, string $message, string $errFile, int $errLine): bool {
            throw new \ErrorException($message, 0, $severity, $errFile, $errLine);
        });
        try {
            (static function (string $__file, array $data, callable $e): void {
                require $__file;
            })($file, $data, $e);
            return (string) ob_get_clean();
        } catch (Throwable $t) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw new NotificationException("Template failed: " . basename($file) . ': ' . $t->getMessage(), 0, $t);
        } finally {
            restore_error_handler();
        }
    }
}
