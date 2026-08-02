<?php

declare(strict_types=1);

namespace Elvesora\DomainLookup\Exception;

final class ValidationException extends DomainLookupException
{
    /**
     * @return array<string, mixed>
     */
    public function errors(): array
    {
        $errors = $this->responseBody['errors'] ?? [];

        return is_array($errors) ? $errors : [];
    }
}

