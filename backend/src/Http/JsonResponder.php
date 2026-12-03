<?php
declare(strict_types=1);

namespace Adashe\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;

/** Builds PRD-shaped JSON responses. */
final class JsonResponder
{
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public function __construct(private readonly Psr17Factory $factory = new Psr17Factory())
    {
    }

    /** { "data": [...], "meta": {...} } — collection envelope (Detailed Endpoints PRD §1.2). @param array<string,mixed> $meta */
    public function collection(array $data, array $meta): ResponseInterface
    {
        return $this->json(['data' => $data, 'meta' => $meta], 200);
    }

    /** { "data": ... } */
    public function data(mixed $data, int $status = 200): ResponseInterface
    {
        return $this->json(['data' => $data], $status);
    }

    /** @param array<string,mixed> $details */
    public function error(int $status, string $code, string $message, array $details = []): ResponseInterface
    {
        return $this->json(['error' => [
            'code' => $code,
            'message' => $message,
            'details' => $details === [] ? new \stdClass() : $details,
        ]], $status);
    }

    /** Pre-encoded JSON body (idempotent replays must be byte-identical). */
    public function raw(string $json, int $status): ResponseInterface
    {
        return $this->factory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withBody($this->factory->createStream($json));
    }

    public function noContent(): ResponseInterface
    {
        return $this->factory->createResponse(204);
    }

    /**
     * text/csv download (reports, audit-log export). Cells that a spreadsheet would run as a formula
     * (=, +, -, @, tab, CR) are prefixed with ' (CSV injection). Nested values are written as JSON.
     * @param list<string> $columns
     * @param list<array<string,mixed>> $rows
     */
    public function csv(string $filename, array $columns, array $rows): ResponseInterface
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, $columns, ',', '"', '');
        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $c) {
                $v = $row[$c] ?? null;
                $v = is_array($v) ? json_encode($v, self::FLAGS) : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
                if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !is_numeric($v)) {
                    $v = "'" . $v;
                }
                $line[] = $v;
            }
            fputcsv($out, $line, ',', '"', '');
        }
        rewind($out);
        $body = (string) stream_get_contents($out);
        fclose($out);
        return $this->factory->createResponse(200)
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"')
            ->withBody($this->factory->createStream($body));
    }

    /** @param array<string,mixed> $payload */
    public function json(array $payload, int $status): ResponseInterface
    {
        return $this->factory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withBody($this->factory->createStream(json_encode($payload, self::FLAGS)));
    }
}
