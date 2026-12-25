<?php

declare(strict_types=1);

namespace Elvesora\DomainLookup;

use Elvesora\DomainLookup\Exception\InvalidResponseException;
use JsonSerializable;

final class DomainLookupResult implements JsonSerializable
{
    /**
     * @param list<string>         $reasons
     * @param list<string>         $lowerReasons
     * @param array<string, mixed> $raw
     */
    private function __construct(
        public readonly string $message,
        public readonly string $companyName,
        public readonly ?string $normalizedCompanyName,
        public readonly ?string $domain,
        public readonly ?string $linkedinUrl,
        public readonly ?string $industry,
        public readonly ?string $subIndustry,
        public readonly ?string $sector,
        public readonly int $confidence,
        public readonly ?bool $isLive,
        public readonly array $reasons,
        public readonly array $lowerReasons,
        public readonly bool $cached,
        public readonly bool $found,
        public readonly ?int $remaining,
        public readonly ?int $limit,
        public readonly ?string $requestId,
        private readonly array $raw,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, ?string $requestId = null): self
    {
        if (($data['success'] ?? null) !== true) {
            throw self::invalid('The response does not contain a successful lookup.', $data, $requestId);
        }

        $message = self::requiredString($data, 'message', $requestId);
        $companyName = self::requiredString($data, 'company_name', $requestId);
        $normalizedCompanyName = self::nullableString($data, 'normalized_company_name', $requestId);
        $domain = self::nullableString($data, 'domain', $requestId);
        $linkedinUrl = self::nullableString($data, 'linkedin_url', $requestId);
        $industry = self::nullableString($data, 'industry', $requestId);
        $subIndustry = self::nullableString($data, 'sub_industry', $requestId);
        $sector = self::nullableString($data, 'sector', $requestId);

        $found = $data['found'] ?? null;
        if (!is_bool($found)) {
            throw self::invalid('The response field "found" must be a boolean.', $data, $requestId);
        }

        $confidence = $data['confidence'] ?? null;
        if (!is_int($confidence)) {
            throw self::invalid('The response field "confidence" must be an integer.', $data, $requestId);
        }

        if ($found && ($domain === null || $confidence < 1 || $confidence > 100)) {
            throw self::invalid('A found result must have a domain and confidence from 1 to 100.', $data, $requestId);
        }

        if (!$found && ($domain !== null || $confidence !== 0)) {
            throw self::invalid('A not-found result must have a null domain and zero confidence.', $data, $requestId);
        }

        $isLive = $data['is_live'] ?? null;
        if ($isLive !== null && !is_bool($isLive)) {
            throw self::invalid('The response field "is_live" must be a boolean or null.', $data, $requestId);
        }

        $cached = $data['cached'] ?? null;
        if (!is_bool($cached)) {
            throw self::invalid('The response field "cached" must be a boolean.', $data, $requestId);
        }

        $remaining = $data['remaining'] ?? null;
        $limit = $data['limit'] ?? null;
        if (
            (array_key_exists('remaining', $data) && (!is_int($remaining) || $remaining < 0))
            || (array_key_exists('limit', $data) && (!is_int($limit) || $limit < 0))
        ) {
            throw self::invalid('The response quota fields must be non-negative integers.', $data, $requestId);
        }

        return new self(
            message: $message,
            companyName: $companyName,
            normalizedCompanyName: $normalizedCompanyName,
            domain: $domain,
            linkedinUrl: $linkedinUrl,
            industry: $industry,
            subIndustry: $subIndustry,
            sector: $sector,
            confidence: $confidence,
            isLive: $isLive,
            reasons: self::stringList($data, 'reasons', $requestId),
            lowerReasons: self::stringList($data, 'lower_reasons', $requestId),
            cached: $cached,
            found: $found,
            remaining: $remaining,
            limit: $limit,
            requestId: $requestId,
            raw: $data,
        );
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

    /**
     * @param array<string, mixed> $data
     */
    private static function requiredString(array $data, string $key, ?string $requestId): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw self::invalid(sprintf('The response field "%s" must be a non-empty string.', $key), $data, $requestId);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function nullableString(array $data, string $key, ?string $requestId): ?string
    {
        $value = $data[$key] ?? null;
        if ($value !== null && (!is_string($value) || trim($value) === '')) {
            throw self::invalid(sprintf('The response field "%s" must be a non-empty string or null.', $key), $data, $requestId);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function stringList(array $data, string $key, ?string $requestId): array
    {
        $value = $data[$key] ?? [];
        if (!is_array($value) || !array_is_list($value)) {
            throw self::invalid(sprintf('The response field "%s" must be a list.', $key), $data, $requestId);
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw self::invalid(sprintf('The response field "%s" must contain only strings.', $key), $data, $requestId);
            }
        }

        /** @var list<string> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function invalid(string $message, array $data, ?string $requestId): InvalidResponseException
    {
        return new InvalidResponseException(
            message: $message,
            statusCode: 200,
            errorType: 'invalid_response',
            retryable: true,
            responseBody: $data,
            requestId: $requestId,
        );
    }
}

