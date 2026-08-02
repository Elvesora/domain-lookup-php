<?php

declare(strict_types=1);

namespace Elvesora\DomainLookup;

use Elvesora\DomainLookup\Exception\InvalidResponseException;
use JsonSerializable;

final class PingResult implements JsonSerializable
{
    /**
     * @param array<string, mixed> $raw
     */
    private function __construct(
        public readonly string $status,
        public readonly ?string $requestId,
        private readonly array $raw,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, ?string $requestId = null): self
    {
        if (($data['status'] ?? null) !== 'ok') {
            throw new InvalidResponseException(
                message: 'The Domain Lookup API returned an invalid ping response.',
                statusCode: 200,
                errorType: 'invalid_response',
                retryable: true,
                responseBody: $data,
                requestId: $requestId,
            );
        }

        return new self('ok', $requestId, $data);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->raw;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
