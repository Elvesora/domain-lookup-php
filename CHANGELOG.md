# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.0.0] - 2026-12-26

### Changed

- **Breaking:** API requests go to https://www.elvesora.com. Remove any override with the old address.
- **Breaking:** `remaining` and `limit` on `DomainLookupResult` are nullable. The API no longer returns balances, so they are null. Values that are present must still be non-negative integers.

### Fixed

- A temporary provider rate limit (HTTP 429, `rate_limited`) throws a retryable `ApiException` instead of `UsageLimitException`.

## [1.0.0] - 2026-08-01

### Added

- Initial framework-independent Company Domain Lookup client.
- Authenticated token-health check that does not run a lookup.
- Typed lookup results and API, validation, usage-limit, transport, and response exceptions.
- Request ID propagation, configurable timeouts, and mocked contract tests.
