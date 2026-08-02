<?php

declare(strict_types=1);

namespace Elvesora\DomainLookup\Exception;

use RuntimeException;
use Throwable;

class DomainLookupException extends RuntimeException
{
    /**
     * @param array<string, mixed> $responseBody
     */
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        public readonly ?string $errorType = null,
        public readonly bool $retryable = false,
        public readonly ?int $retryAfter = null,
        public readonly array $responseBody = [],
        public readonly ?string $requestId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode ?? 0, $previous);
    }
}

