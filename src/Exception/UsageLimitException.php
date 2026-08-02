<?php

declare(strict_types=1);

namespace Elvesora\DomainLookup\Exception;

final class UsageLimitException extends DomainLookupException
{
    public function limit(): ?int
    {
        $limit = $this->responseBody['limit'] ?? null;

        return is_int($limit) ? $limit : null;
    }

    public function remaining(): ?int
    {
        $remaining = $this->responseBody['remaining'] ?? null;

        return is_int($remaining) ? $remaining : null;
    }
}

