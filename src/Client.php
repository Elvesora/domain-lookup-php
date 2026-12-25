<?php

declare(strict_types=1);

namespace Elvesora\DomainLookup;

use Elvesora\DomainLookup\Contracts\DomainLookupClientInterface;
use Elvesora\DomainLookup\Exception\ApiException;
use Elvesora\DomainLookup\Exception\AuthenticationException;
use Elvesora\DomainLookup\Exception\InvalidResponseException;
use Elvesora\DomainLookup\Exception\TransportException;
use Elvesora\DomainLookup\Exception\UsageLimitException;
use Elvesora\DomainLookup\Exception\ValidationException;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Message\ResponseInterface;

final class Client implements DomainLookupClientInterface
{
    public const DEFAULT_BASE_URL = 'https://www.elvesora.com/api';

    public const LOOKUP_PATH = '/prospecting/company';

    public const PING_PATH = '/prospecting/ping';

    private readonly ClientInterface $httpClient;

    private readonly string $apiKey;

    private readonly string $baseUrl;

    private readonly float $timeout;

    private readonly float $connectTimeout;

    private readonly string $userAgent;

    public function __construct(
        string $apiKey,
        ?ClientInterface $httpClient = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        float $timeout = 100.0,
        float $connectTimeout = 10.0,
        string $userAgent = 'Elvesora-Domain-Lookup-PHP',
    ) {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            throw new InvalidArgumentException('The Domain Lookup API key cannot be empty.');
        }

        $baseUrl = rtrim(trim($baseUrl), '/');
        $parts = parse_url($baseUrl);
        if (
            filter_var($baseUrl, FILTER_VALIDATE_URL) === false
            || !is_array($parts)
            || !is_string($parts['scheme'] ?? null)
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || !is_string($parts['host'] ?? null)
            || isset($parts['query'])
            || isset($parts['fragment'])
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new InvalidArgumentException('The Domain Lookup base URL must be a valid HTTP or HTTPS URL.');
        }

        if ($timeout <= 0) {
            throw new InvalidArgumentException('The request timeout must be greater than zero.');
        }

        if ($connectTimeout <= 0) {
            throw new InvalidArgumentException('The connection timeout must be greater than zero.');
        }

        $userAgent = trim($userAgent);
        if ($userAgent === '') {
            throw new InvalidArgumentException('The user agent cannot be empty.');
        }

        $this->apiKey = $apiKey;
        $this->httpClient = $httpClient ?? new HttpClient();
        $this->baseUrl = $baseUrl;
        $this->timeout = $timeout;
        $this->connectTimeout = min($connectTimeout, $timeout);
        $this->userAgent = $userAgent;
    }

    public function lookup(
        string $companyName,
        ?string $additionalContext = null,
        ?string $requestId = null,
    ): DomainLookupResult {
        $companyName = trim($companyName);
        $this->assertLength($companyName, 'company name', 255, false);

        if ($additionalContext !== null) {
            $additionalContext = trim($additionalContext);
            if ($additionalContext === '') {
                $additionalContext = null;
            } else {
                $this->assertLength($additionalContext, 'additional context', 2000, true);
            }
        }

        $requestId = $this->resolveRequestId($requestId);

        $payload = ['company_name' => $companyName];
        if ($additionalContext !== null) {
            $payload['additional_context'] = $additionalContext;
        }

        [$response, $data, $responseRequestId] = $this->send('POST', self::LOOKUP_PATH, $payload, $requestId);
        $statusCode = $response->getStatusCode();

        if ($statusCode >= 200 && $statusCode < 300) {
            return DomainLookupResult::fromArray($data, $responseRequestId);
        }

        $this->throwForErrorResponse($response, $data, $responseRequestId);
    }

    public function ping(?string $requestId = null): PingResult
    {
        $requestId = $this->resolveRequestId($requestId);
        [$response, $data, $responseRequestId] = $this->send('GET', self::PING_PATH, null, $requestId);
        $statusCode = $response->getStatusCode();

        if ($statusCode >= 200 && $statusCode < 300) {
            return PingResult::fromArray($data, $responseRequestId);
        }

        $this->throwForErrorResponse($response, $data, $responseRequestId);
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function timeout(): float
    {
        return $this->timeout;
    }

    public function connectTimeout(): float
    {
        return $this->connectTimeout;
    }

    /**
     * @param array<string, string>|null $payload
     * @return array{ResponseInterface, array<string, mixed>, string}
     */
    private function send(string $method, string $path, ?array $payload, string $requestId): array
    {
        $options = [
            'connect_timeout' => $this->connectTimeout,
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$this->apiKey,
                'Content-Type' => 'application/json',
                'User-Agent' => $this->userAgent,
                'X-Request-Id' => $requestId,
            ],
            'http_errors' => false,
            'timeout' => $this->timeout,
        ];

        if ($payload !== null) {
            $options['json'] = $payload;
        }

        try {
            $response = $this->httpClient->request($method, $this->baseUrl.$path, $options);
        } catch (GuzzleException $exception) {
            throw new TransportException(
                message: 'The Domain Lookup request could not be completed.',
                errorType: 'transport_error',
                retryable: true,
                requestId: $requestId,
                previous: $exception,
            );
        }

        $responseRequestId = trim($response->getHeaderLine('X-Request-Id')) ?: $requestId;

        return [$response, $this->decode($response, $responseRequestId), $responseRequestId];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response, string $requestId): array
    {
        $contents = (string) $response->getBody();

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidResponseException(
                message: 'The Domain Lookup API returned malformed JSON.',
                statusCode: $response->getStatusCode(),
                errorType: 'invalid_response',
                retryable: $response->getStatusCode() >= 500,
                requestId: $requestId,
                previous: $exception,
            );
        }

        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidResponseException(
                message: 'The Domain Lookup API returned an unexpected response body.',
                statusCode: $response->getStatusCode(),
                errorType: 'invalid_response',
                retryable: $response->getStatusCode() >= 500,
                requestId: $requestId,
            );
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return never
     */
    private function throwForErrorResponse(ResponseInterface $response, array $data, string $requestId): never
    {
        $statusCode = $response->getStatusCode();
        $message = is_string($data['message'] ?? null) && trim($data['message']) !== ''
            ? $data['message']
            : 'The Domain Lookup API returned an error.';
        $retryAfter = $this->retryAfter($response, $data);

        if ($statusCode === 401) {
            throw new AuthenticationException(
                message: $message,
                statusCode: $statusCode,
                errorType: 'authentication_failed',
                responseBody: $data,
                requestId: $requestId,
            );
        }

        if ($statusCode === 422) {
            throw new ValidationException(
                message: $message,
                statusCode: $statusCode,
                errorType: 'validation_error',
                responseBody: $data,
                requestId: $requestId,
            );
        }

        // A provider rate limit is temporary and is not a lack of credits.
        if ($statusCode === 429 && ($data['error_type'] ?? null) !== 'rate_limited') {
            throw new UsageLimitException(
                message: $message,
                statusCode: $statusCode,
                errorType: 'usage_limit',
                retryAfter: $retryAfter,
                responseBody: $data,
                requestId: $requestId,
            );
        }

        $errorType = is_string($data['error_type'] ?? null) && trim($data['error_type']) !== ''
            ? $data['error_type']
            : 'api_error';
        $retryable = ($data['retryable'] ?? null) === true
            || in_array($statusCode, [408, 500, 502, 503, 504], true);

        throw new ApiException(
            message: $message,
            statusCode: $statusCode,
            errorType: $errorType,
            retryable: $retryable,
            retryAfter: $retryAfter,
            responseBody: $data,
            requestId: $requestId,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function retryAfter(ResponseInterface $response, array $data): ?int
    {
        $retryAfter = $data['retry_after'] ?? $response->getHeaderLine('Retry-After');

        return is_numeric($retryAfter) ? max(1, (int) $retryAfter) : null;
    }

    private function assertLength(string $value, string $label, int $maximum, bool $allowEmpty): void
    {
        if (!$allowEmpty && $value === '') {
            throw new InvalidArgumentException(sprintf('The %s cannot be empty.', $label));
        }

        $length = mb_strlen($value, 'UTF-8');
        if ($length > $maximum) {
            throw new InvalidArgumentException(sprintf('The %s cannot exceed %d characters.', $label, $maximum));
        }
    }

    private function isValidRequestId(string $requestId): bool
    {
        $length = strlen($requestId);

        return $length >= 8
            && $length <= 128
            && preg_match('/^[A-Za-z0-9_.:-]+$/', $requestId) === 1;
    }

    private function resolveRequestId(?string $requestId): string
    {
        $requestId = $requestId === null ? $this->generateRequestId() : trim($requestId);
        if (!$this->isValidRequestId($requestId)) {
            throw new InvalidArgumentException('The request ID must be 8 to 128 characters and contain only letters, numbers, dots, underscores, colons, or hyphens.');
        }

        return $requestId;
    }

    private function generateRequestId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
