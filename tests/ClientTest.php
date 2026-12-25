<?php

declare(strict_types=1);

namespace Elvesora\DomainLookup\Tests;

use ArrayObject;
use Elvesora\DomainLookup\Client;
use Elvesora\DomainLookup\DomainLookupResult;
use Elvesora\DomainLookup\Exception\ApiException;
use Elvesora\DomainLookup\Exception\AuthenticationException;
use Elvesora\DomainLookup\Exception\InvalidResponseException;
use Elvesora\DomainLookup\Exception\TransportException;
use Elvesora\DomainLookup\Exception\UsageLimitException;
use Elvesora\DomainLookup\Exception\ValidationException;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use OutOfBoundsException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class ClientTest extends TestCase
{
    public function testCompletedLookupsWithoutQuotaFields(): void
    {
        foreach ([$this->foundResponse(), $this->notFoundResponse()] as $payload) {
            unset($payload['limit'], $payload['remaining']);
            $result = \Elvesora\DomainLookup\DomainLookupResult::fromArray($payload);
            self::assertNull($result->remaining);
            self::assertNull($result->limit);
            self::assertSame($payload, $result->toArray());
        }
    }

    public function test_it_sends_the_customer_api_contract_and_maps_a_found_result(): void
    {
        $history = new HistoryContainer();
        $client = $this->client([
            $this->jsonResponse(200, $this->foundResponse(), ['X-Request-Id' => 'response-request-id']),
        ], $history);

        $result = $client->lookup('  Acme Corporation  ', '  US software company  ', 'client-request-id');

        self::assertTrue($result->found);
        self::assertSame('acme.com', $result->domain);
        self::assertSame(92, $result->confidence);
        self::assertSame('response-request-id', $result->requestId);
        self::assertSame(95, $result->remaining);
        self::assertSame($this->foundResponse(), $result->toArray());

        self::assertCount(1, $history);
        $entry = $history->entry(0);
        $request = $entry['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://example.test/api/prospecting/company', (string) $request->getUri());
        self::assertSame('Bearer secret-api-key', $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        self::assertSame('client-request-id', $request->getHeaderLine('X-Request-Id'));
        self::assertSame('Elvesora-Domain-Lookup-PHP', $request->getHeaderLine('User-Agent'));
        self::assertSame([
            'company_name' => 'Acme Corporation',
            'additional_context' => 'US software company',
        ], json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(12.0, $entry['options']['timeout']);
        self::assertSame(3.0, $entry['options']['connect_timeout']);
        self::assertFalse($entry['options']['http_errors']);
    }

    public function test_it_maps_a_not_found_result_without_treating_it_as_an_error(): void
    {
        $history = new HistoryContainer();
        $client = $this->client([$this->jsonResponse(200, $this->notFoundResponse())], $history);

        $result = $client->lookup('Unknown Company', '   ');

        self::assertFalse($result->found);
        self::assertNull($result->domain);
        self::assertSame(0, $result->confidence);
        self::assertNull($result->isLive);
        $entry = $history->entry(0);
        self::assertArrayNotHasKey('additional_context', json_decode(
            (string) $entry['request']->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        ));
    }

    public function test_it_checks_an_api_token_without_running_a_lookup(): void
    {
        $history = new HistoryContainer();
        $client = $this->client([
            $this->jsonResponse(200, ['status' => 'ok'], ['X-Request-Id' => 'ping-response-id']),
        ], $history);

        $result = $client->ping('ping-request-id');

        self::assertSame('ok', $result->status);
        self::assertSame('ping-response-id', $result->requestId);
        self::assertSame(['status' => 'ok'], $result->toArray());

        $entry = $history->entry(0);
        self::assertSame('GET', $entry['request']->getMethod());
        self::assertSame('https://example.test/api/prospecting/ping', (string) $entry['request']->getUri());
        self::assertSame('Bearer secret-api-key', $entry['request']->getHeaderLine('Authorization'));
        self::assertSame('', (string) $entry['request']->getBody());
    }

    public function test_input_limits_count_unicode_characters_instead_of_bytes(): void
    {
        $history = new HistoryContainer();
        $client = $this->client([$this->jsonResponse(200, $this->foundResponse())], $history);
        $companyName = str_repeat('é', 255);

        $client->lookup($companyName);

        $entry = $history->entry(0);
        self::assertSame(
            $companyName,
            json_decode((string) $entry['request']->getBody(), true, 512, JSON_THROW_ON_ERROR)['company_name'],
        );

        $this->expectException(InvalidArgumentException::class);
        $client->lookup(str_repeat('é', 256));
    }

    public function test_it_throws_a_typed_authentication_exception(): void
    {
        $history = new HistoryContainer();
        $client = $this->client([
            $this->jsonResponse(401, ['message' => 'Unauthorized'], ['X-Request-Id' => 'server-request-id']),
        ], $history);

        try {
            $client->lookup('Acme');
            self::fail('Expected an authentication exception.');
        } catch (AuthenticationException $exception) {
            self::assertSame(401, $exception->statusCode);
            self::assertSame('authentication_failed', $exception->errorType);
            self::assertFalse($exception->retryable);
            self::assertSame('server-request-id', $exception->requestId);
        }
    }

    public function test_it_exposes_server_validation_errors(): void
    {
        $history = new HistoryContainer();
        $client = $this->client([
            $this->jsonResponse(422, [
                'message' => 'The given data was invalid.',
                'errors' => ['company_name' => ['The company name field is required.']],
            ]),
        ], $history);

        try {
            $client->lookup('Acme');
            self::fail('Expected a validation exception.');
        } catch (ValidationException $exception) {
            self::assertSame(422, $exception->statusCode);
            self::assertSame(['company_name' => ['The company name field is required.']], $exception->errors());
            self::assertFalse($exception->retryable);
        }
    }

    public function test_it_exposes_usage_limit_metadata(): void
    {
        $history = new HistoryContainer();
        $client = $this->client([
            $this->jsonResponse(429, [
                'success' => false,
                'message' => 'Request limit exceeded. Please upgrade your plan.',
                'limit' => 100,
                'remaining' => 0,
            ], ['Retry-After' => '120']),
        ], $history);

        try {
            $client->lookup('Acme');
            self::fail('Expected a usage limit exception.');
        } catch (UsageLimitException $exception) {
            self::assertSame(100, $exception->limit());
            self::assertSame(0, $exception->remaining());
            self::assertSame(120, $exception->retryAfter);
            self::assertFalse($exception->retryable);
        }
    }

    public function test_a_provider_rate_limit_is_retryable(): void
    {
        $history = new HistoryContainer();
        $client = $this->client([
            $this->jsonResponse(429, [
                'success' => false,
                'message' => 'Domain lookup provider is temporarily rate limited. Please retry shortly.',
                'error_type' => 'rate_limited',
                'retryable' => true,
                'retry_after' => 60,
            ]),
        ], $history);

        try {
            $client->lookup('Acme');
            self::fail('Expected a retryable API exception.');
        } catch (ApiException $exception) {
            self::assertSame('rate_limited', $exception->errorType);
            self::assertTrue($exception->retryable);
            self::assertSame(60, $exception->retryAfter);
        }
    }

    public function test_it_preserves_typed_retryable_api_failures(): void
    {
        $history = new HistoryContainer();
        $client = $this->client([
            $this->jsonResponse(502, [
                'success' => false,
                'message' => 'Domain lookup provider returned an invalid response.',
                'error_type' => 'lookup_invalid_response',
                'retryable' => true,
                'retry_after' => 60,
            ]),
        ], $history);

        try {
            $client->lookup('Acme');
            self::fail('Expected an API exception.');
        } catch (ApiException $exception) {
            self::assertSame(502, $exception->statusCode);
            self::assertSame('lookup_invalid_response', $exception->errorType);
            self::assertTrue($exception->retryable);
            self::assertSame(60, $exception->retryAfter);
        }
    }

    public function test_it_rejects_malformed_json_and_invalid_success_shapes(): void
    {
        $history = new HistoryContainer();
        $client = $this->client([
            new Response(200, [], '{not-json'),
            $this->jsonResponse(200, array_merge($this->foundResponse(), ['confidence' => 0])),
        ], $history);

        try {
            $client->lookup('Acme');
            self::fail('Expected malformed JSON to fail.');
        } catch (InvalidResponseException $exception) {
            self::assertSame('invalid_response', $exception->errorType);
        }

        $this->expectException(InvalidResponseException::class);
        $client->lookup('Acme');
    }

    public function test_it_rejects_application_responses_with_invalid_reason_lists(): void
    {
        $invalidReasonFields = [
            [
                'overrides' => ['reasons' => [123]],
                'message' => 'The response field "reasons" must contain only strings.',
            ],
            [
                'overrides' => ['reasons' => ['reason' => 'Associative lists are invalid']],
                'message' => 'The response field "reasons" must be a list.',
            ],
            [
                'overrides' => ['lower_reasons' => [123]],
                'message' => 'The response field "lower_reasons" must contain only strings.',
            ],
            [
                'overrides' => ['lower_reasons' => ['concern' => 'Associative lists are invalid']],
                'message' => 'The response field "lower_reasons" must be a list.',
            ],
        ];

        foreach ($invalidReasonFields as $case) {
            try {
                DomainLookupResult::fromArray(
                    array_replace($this->foundResponse(), $case['overrides']),
                    'contract-request-id',
                );
                self::fail('Expected an invalid application reason list to be rejected.');
            } catch (InvalidResponseException $exception) {
                self::assertSame($case['message'], $exception->getMessage());
                self::assertSame(200, $exception->statusCode);
                self::assertSame('invalid_response', $exception->errorType);
                self::assertTrue($exception->retryable);
                self::assertSame('contract-request-id', $exception->requestId);
            }
        }
    }

    public function test_it_wraps_transport_failures_without_exposing_the_api_key(): void
    {
        $history = new HistoryContainer();
        $request = new Request('POST', 'https://example.test/api/prospecting/company');
        $client = $this->client([new ConnectException('Connection failed', $request)], $history);

        try {
            $client->lookup('Acme', requestId: 'transport-request-id');
            self::fail('Expected a transport exception.');
        } catch (TransportException $exception) {
            self::assertTrue($exception->retryable);
            self::assertSame('transport_error', $exception->errorType);
            self::assertSame('transport-request-id', $exception->requestId);
            self::assertStringNotContainsString('secret-api-key', $exception->getMessage());
        }
    }

    public function test_it_validates_configuration_and_input_before_sending_a_request(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Client('');
    }

    public function test_it_rejects_base_urls_that_cannot_be_safely_extended_with_api_paths(): void
    {
        foreach ([
            'https://example.test/api?tenant=one',
            'https://example.test/api#fragment',
            'https://user:password@example.test/api',
        ] as $baseUrl) {
            try {
                new Client('secret-api-key', baseUrl: $baseUrl);
                self::fail(sprintf('Expected base URL "%s" to be rejected.', $baseUrl));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_it_accepts_case_insensitive_http_schemes(): void
    {
        $client = new Client('secret-api-key', baseUrl: 'HTTPS://example.test/api/');

        self::assertSame('HTTPS://example.test/api', $client->baseUrl());
    }

    public function test_it_rejects_invalid_lookup_input_before_sending_a_request(): void
    {
        $history = new HistoryContainer();
        $client = $this->client([], $history);

        foreach ([
            static fn () => $client->lookup('   '),
            static fn () => $client->lookup(str_repeat('a', 256)),
            static fn () => $client->lookup('Acme', str_repeat('a', 2001)),
            static fn () => $client->lookup('Acme', requestId: 'bad id'),
        ] as $operation) {
            try {
                $operation();
                self::fail('Expected invalid input to fail.');
            } catch (InvalidArgumentException) {
                // Expected.
            }
        }

        self::assertCount(0, $history);
    }

    /**
     * @param list<Response|\Throwable> $responses
     */
    private function client(array $responses, HistoryContainer $history): Client
    {
        $mock = new MockHandler($responses);
        $handler = static function (RequestInterface $request, array $options) use ($mock, $history): PromiseInterface {
            $history[] = [
                'request' => $request,
                'options' => $options,
            ];

            return $mock($request, $options);
        };
        $stack = HandlerStack::create($handler);

        return new Client(
            apiKey: 'secret-api-key',
            httpClient: new HttpClient(['handler' => $stack]),
            baseUrl: 'https://example.test/api/',
            timeout: 12,
            connectTimeout: 3,
        );
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    private function jsonResponse(int $status, array $data, array $headers = []): Response
    {
        return new Response(
            $status,
            array_merge(['Content-Type' => 'application/json'], $headers),
            json_encode($data, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function foundResponse(): array
    {
        return [
            'success' => true,
            'message' => 'Company lookup completed',
            'company_name' => 'Acme Corporation',
            'normalized_company_name' => 'acme corporation',
            'domain' => 'acme.com',
            'linkedin_url' => 'https://www.linkedin.com/company/acme',
            'industry' => 'Software',
            'sub_industry' => 'B2B Software',
            'sector' => 'Technology',
            'confidence' => 92,
            'is_live' => true,
            'reasons' => ['Company name matches website brand'],
            'lower_reasons' => [],
            'cached' => false,
            'found' => true,
            'remaining' => 95,
            'limit' => 100,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function notFoundResponse(): array
    {
        return [
            'success' => true,
            'message' => 'No domain found for this company.',
            'company_name' => 'Unknown Company',
            'normalized_company_name' => 'unknown company',
            'domain' => null,
            'linkedin_url' => null,
            'industry' => null,
            'sub_industry' => null,
            'sector' => null,
            'confidence' => 0,
            'is_live' => null,
            'reasons' => ['No reliable public domain matched this company.'],
            'lower_reasons' => [],
            'cached' => false,
            'found' => false,
            'remaining' => 94,
            'limit' => 100,
        ];
    }
}

/**
 * @extends ArrayObject<int, array{request: RequestInterface, options: array<mixed>}>
 */
final class HistoryContainer extends ArrayObject
{
    /**
     * @return array{request: RequestInterface, options: array<mixed>}
     */
    public function entry(int $index): array
    {
        if (!$this->offsetExists($index)) {
            throw new OutOfBoundsException(sprintf('History entry %d does not exist.', $index));
        }

        $entry = $this->offsetGet($index);
        if ($entry === null) {
            throw new OutOfBoundsException(sprintf('History entry %d is empty.', $index));
        }

        return $entry;
    }
}
