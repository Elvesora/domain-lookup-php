# Elvesora Domain Lookup for PHP

**Upgrading to 2.0.0.** The API moved to `https://www.elvesora.com`. Remove any old base URL override. `remaining` and `limit` are now nullable and stay null, because the API no longer returns balances.

A framework-independent PHP client for resolving a company name to its official domain with the [Elvesora Company Domain Lookup API](https://www.elvesora.com/products/domain-lookup).

## Requirements

- PHP 8.2 or later
- PHP `mbstring` and `json` extensions
- An Elvesora API key

Obtain and manage the key through the [Company Domain Lookup documentation](https://www.elvesora.com/docs/domain-lookup). Keep it in server-side configuration; never expose it in browser or mobile client code.

## Installation

```console
composer require elvesora/domain-lookup-php
```

## Quick start

```php
<?php

require __DIR__.'/vendor/autoload.php';

use Elvesora\DomainLookup\Client;

$apiKey = getenv('ELVESORA_DOMAIN_LOOKUP_API_KEY');

if (!is_string($apiKey) || trim($apiKey) === '') {
    throw new RuntimeException('ELVESORA_DOMAIN_LOOKUP_API_KEY is not configured.');
}

$client = new Client($apiKey);

$result = $client->lookup(
    companyName: 'Acme Corporation',
    additionalContext: 'US software company',
);

if ($result->found) {
    echo $result->domain;       // acme.com
    echo $result->confidence;   // 1-100
} else {
    echo 'No reliable domain was found.';
}
```

The package does not load a `.env` file. If your application uses a dotenv library or framework environment loader, initialize it before reading the key and constructing the client.

A not-found lookup is a successful API result: `found` is `false`, `domain` is `null`, and `confidence` is `0`.

`companyName` must be non-empty and no longer than 255 characters. Optional `additionalContext` is trimmed, treats an empty string as absent, and cannot exceed 2,000 characters. The client rejects invalid local input before sending an HTTP request, so those local failures consume no lookup credit.

To validate the API key without consuming lookup allowance:

```php
$health = $client->ping();

echo $health->status; // ok
```

## Result fields

`DomainLookupResult` exposes readonly properties for:

- `companyName`, `normalizedCompanyName`, and `message`
- `domain`, `found`, `confidence`, and `isLive`
- `linkedinUrl`, `industry`, `subIndustry`, and `sector`
- `reasons`, `lowerReasons`, and `cached`
- `remaining` and `limit`, null when the API does not return them
- `requestId` for support and trace correlation

Use `$result->toArray()` or `json_encode($result)` when an array or JSON payload is more convenient.

## Errors

```php
use Elvesora\DomainLookup\Exception\AuthenticationException;
use Elvesora\DomainLookup\Exception\DomainLookupException;
use Elvesora\DomainLookup\Exception\UsageLimitException;
use Elvesora\DomainLookup\Exception\ValidationException;

try {
    $client = new Client($apiKey);
    $result = $client->lookup('Acme Corporation');
} catch (\InvalidArgumentException $exception) {
    // Invalid local configuration, lookup input, timeout, base URL, or request ID.
} catch (AuthenticationException $exception) {
    // The API rejected an invalid or revoked API key.
} catch (ValidationException $exception) {
    // The API returned HTTP 422 validation errors.
    $errors = $exception->errors();
} catch (UsageLimitException $exception) {
    // The team has no credits left. Do not retry until credits are added.
} catch (DomainLookupException $exception) {
    if ($exception->retryable) {
        $retryAfter = $exception->retryAfter;
    }

    $requestId = $exception->requestId;
}
```

### Exception reference

| Exception | When it is thrown |
| --- | --- |
| `\InvalidArgumentException` | Empty or invalid local configuration, lookup input, or request ID; no HTTP request is sent. |
| `AuthenticationException` | The API returns HTTP 401 for an invalid or revoked key. |
| `ValidationException` | The API returns HTTP 422. Use `errors()` for field-level validation messages. |
| `UsageLimitException` | The API returns HTTP 429 because the team does not have enough credits. `limit()` and `remaining()` return null when the API does not send them. |
| `ApiException` | The API returns another non-success HTTP response. HTTP 429 with `errorType` `rate_limited` is temporary: `retryable` is true and `retryAfter` holds the delay in seconds. |
| `InvalidResponseException` | The API response is not valid JSON, is not a JSON object, or violates the expected result contract. |
| `TransportException` | The HTTP client cannot complete the request because of a connection, DNS, TLS, or similar transport failure. |

All SDK exceptions extend `DomainLookupException`. It exposes readonly `statusCode`, `errorType`, `retryable`, `retryAfter`, `responseBody`, and `requestId` properties. Constructor and local input failures use PHP's native `\InvalidArgumentException` instead. API keys are never added to exception messages.

## Configuration

```php
$client = new Client(
    apiKey: $apiKey,
    baseUrl: 'https://www.elvesora.com/api',
    timeout: 100,
    connectTimeout: 10,
    userAgent: 'MyApplication/1.0',
);
```

The default customer endpoint is `https://www.elvesora.com/api/prospecting/company`. HTTP and HTTPS custom base URLs are accepted so local and test environments can use the same client.

Timeout values are seconds and must be greater than zero. `connectTimeout` is capped internally at the total `timeout`. A custom base URL must be an absolute HTTP or HTTPS URL with a host and cannot contain embedded credentials, a query string, or a fragment. The user agent must be a non-empty string.

You may pass a custom Guzzle client as the second constructor argument. This is useful for shared handlers, proxies, observability middleware, and deterministic tests.

## Request IDs

Every lookup sends an `X-Request-Id`. The client generates one by default, or you can propagate your own trace identifier:

```php
$result = $client->lookup('Acme Corporation', requestId: 'request-01JABC123XYZ');
```

The response request ID is available on the result and all SDK exceptions.

A custom request ID must be 8 to 128 characters and may contain only letters, numbers, dots, underscores, colons, and hyphens. The SDK throws `InvalidArgumentException` before the request when a custom value is invalid. When no value is supplied, the SDK generates a valid identifier automatically.

## Retries and credits

The client does not retry automatically. A completed lookup costs 20 credits, including a cached match or a no-match result. An error response releases the reservation. If the connection drops before you receive a response, check the request before retrying. The request ID does not prevent duplicate charges.

## Development

```bash
composer install
composer check
```

The test suite uses mocked HTTP responses and sends no requests to the live Elvesora API.

## License

MIT. See [LICENSE](LICENSE).
