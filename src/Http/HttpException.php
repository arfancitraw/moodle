<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use RuntimeException;
use Throwable;

/**
 * HTTP exception carrying an explicit HTTP status code for JSON error responses.
 */
final class HttpException extends RuntimeException
{
    public function __construct(
        public readonly int $statusCode,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
