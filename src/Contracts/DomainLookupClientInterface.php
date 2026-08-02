<?php

declare(strict_types=1);

namespace Elvesora\DomainLookup\Contracts;

use Elvesora\DomainLookup\DomainLookupResult;
use Elvesora\DomainLookup\PingResult;

interface DomainLookupClientInterface
{
    public function lookup(
        string $companyName,
        ?string $additionalContext = null,
        ?string $requestId = null,
    ): DomainLookupResult;

    public function ping(?string $requestId = null): PingResult;
}
