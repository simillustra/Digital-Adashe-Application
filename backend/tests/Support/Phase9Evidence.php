<?php
declare(strict_types=1);

namespace Adashe\Tests\Support;

/**
 * Phase 9 evidence: each suite records what it verified (only after its assertions passed); with
 * PHASE9_EVIDENCE_DIR set, every suite writes <dir>/<suite>.json at the end of the run. bin/phase9-report.php
 * turns those files into E2E_REPORT.md / the evidence tables of SECURITY_REPORT.md.
 */
final class Phase9Evidence
{
    /** @var array<string,array<string,array<string,mixed>>> suite → case → facts */
    private static array $data = [];

    /** @param array<string,mixed> $facts */
    public static function record(string $suite, string $case, array $facts): void
    {
        self::$data[$suite][$case] = $facts + ['result' => 'PASS'];
    }

    public static function flush(string $suite): void
    {
        $dir = getenv('PHASE9_EVIDENCE_DIR');
        if (!$dir || !isset(self::$data[$suite])) {
            return;
        }
        @mkdir($dir, 0775, true);
        $file = "$dir/$suite.json";
        $old = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        file_put_contents($file, json_encode(array_merge($old, self::$data[$suite]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
