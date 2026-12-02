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

    public function noContent(): ResponseInterface
    {
        return $this->factory->createResponse(204);
    }

    /** @param array<string,mixed> $payload */
    public function json(array $payload, int $status): ResponseInterface
    {
        return $this->factory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withBody($this->factory->createStream(json_encode($payload, self::FLAGS)));
    }
}
