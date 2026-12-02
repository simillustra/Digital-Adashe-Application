<?php
declare(strict_types=1);

namespace Adashe\Http\Exception;

use RuntimeException;

/**
 * Any error that maps to the PRD error envelope:
 *   { "error": { "code": "...", "message": "...", "details": { ... } } }
 * Codes follow Backend API-First PRD §3.1 / Detailed Endpoints PRD §1.4.
 */
class ApiException extends RuntimeException
{
    /**
     * @param array<string,mixed>  $details
     * @param array<string,string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }

    /** @param array<string,list<string>> $fieldErrors */
    public static function validation(array $fieldErrors, string $message = 'The given data was invalid.'): self
    {
        return new self(422, 'VALIDATION_ERROR', $message, $fieldErrors);
    }

    public static function malformedJson(): self
    {
        return new self(400, 'VALIDATION_ERROR', 'Malformed JSON request body.');
    }

    public static function unauthenticated(string $message = 'Unauthenticated.'): self
    {
        return new self(401, 'UNAUTHENTICATED', $message, [], ['WWW-Authenticate' => 'Bearer']);
    }

    public static function forbidden(string $message = 'Forbidden.'): self
    {
        return new self(403, 'FORBIDDEN', $message);
    }

    public static function notFound(string $message = 'Resource not found.'): self
    {
        return new self(404, 'NOT_FOUND', $message);
    }

    /** @param array<string,list<string>> $fieldErrors */
    public static function conflict(array $fieldErrors, string $message = 'Resource already exists.'): self
    {
        return new self(409, 'CONFLICT', $message, $fieldErrors);
    }

    public static function rateLimited(int $retryAfterSeconds): self
    {
        return new self(429, 'RATE_LIMITED', 'Too many requests. Please try again later.', [],
            ['Retry-After' => (string) max(1, $retryAfterSeconds)]);
    }
}
