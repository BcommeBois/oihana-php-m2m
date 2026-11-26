# The "Oihana PHP M2M" library - Change Log

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/) and this project adheres to [Semantic Versioning](http://semver.org/).

## [Unreleased]

## [2.1.0] - 2026-11-26

### Added

- **An optional shared cache of the access token (PSR-16)** : the `cache` argument of the constructor and of
  `fromKeyfile()` takes a `Psr\SimpleCache\CacheInterface`. `getToken()` reads the token there before exchanging, and
  writes the exchanged token there, until `REFRESH_SAFETY_MARGIN` seconds before its expiration. The processes of a web
  application (PHP-FPM) share one token instead of performing one exchange per request. Without the argument, the
  client behaves exactly as in 2.0.
- A stale token refused by the API (`401`) is also deleted from the shared cache before the fresh exchange.
- A failing cache never fails a call : its errors are swallowed and reach the new `onCacheFailure()` hook, empty by
  default.
- The `buildCacheKey()` hook, the `CACHE_KEY_PREFIX` and `CACHE_KEY_HASH_LENGTH` constants, and
  `oihana\m2m\schema\CachedTokenField`.
- `__debugInfo()` shows the class of the shared cache, never its content.
- Dependency : `psr/simple-cache` (`^1.0 || ^2.0 || ^3.0`), interfaces only.

## [2.0.0] - 2026-11-26

### ⚠️ BREAKING

- **An answer other than `2xx` raises an `ApiResponseException`.** In 1.x, a `403`, a `404`, a `5xx` or an HTML error
  page came back as the decoded body — often `[]` — without its status. See `documentation/en/upgrading.md`.
- **A failure of the identity provider raises an `IdentityProviderUnavailableException`**, no longer a
  `KeyfileInvalidException` : network failure, `5xx`, `429`, redirection, or a `200` without access token.
- **`https://` is required** for `issuer` and `apiBaseUrl`. `allowInsecure : true` (constructor and `fromKeyfile()`)
  accepts `http://` for local tests.
- **A request path must start with a single `/`**, and hold no backslash : `InvalidArgumentException` otherwise,
  before anything is sent.
- **`doRequest()`** receives the absolute URL (checked by `buildUrl()`) and returns a `Psr\Http\Message\ResponseInterface` ;
  **`decodeResponse()`** takes a `ResponseInterface` and is called for `2xx` answers only.
- **The client cannot be serialized** (`LogicException`).
- **No dependency on `oihana/php-enums`, `oihana/php-files`, `oihana/php-schema` anymore** : code that imported their
  constants through this library must require them itself, or use the library's own constants.

### Added

- `M2MException`, the root of every exception of the library.
- `IdentityProviderUnavailableException` (`getStatusCode()`, `getRetryAfter()`).
- `ApiResponseException` (`getStatusCode()`, `getReason()`, `getDetails()`, `getRetryAfter()`, `getBody()`,
  `isRetryable()` for `429`, `502`, `503`, `504`).
- `FINAL_UNAUTHORIZED_REASONS` and the `isFinalUnauthorized()` hook : a `401` whose `reason` refuses the identity itself
  (`service_inactive`, `service_expired`, `account_disabled`) is not retried.
- The library's own constants : `oihana\m2m\enums\{AuthScheme, HttpHeader, HttpMethod}`, `oihana\m2m\files\FileMimeType`,
  `oihana\m2m\schema\{ApiErrorField, JWTAlgorithm, JwtClaim, Keyfile, TokenRequestField, TokenRequestValue,
  TokenResponseField}`.
- `__debugInfo()` masks the private key and the access token (`MASK`) ; `#[\SensitiveParameter]` on the keyfile.
- `buildUrl()`, `readRetryAfter()`, `toApiResponseException()` extension hooks.
- `CLOCK_SKEW_SECONDS` (the `iat` of the assertion is set 5 s in the past), `DEFAULT_CONNECT_TIMEOUT` (5 s),
  `DEFAULT_TIMEOUT` (15 s).
- `documentation/{en,fr}/upgrading.md`.
- Tests of the critical path with Guzzle's `MockHandler` and a generated RSA key : the signed assertion, the token
  cache, the retry, every exception, the paths, the masked secrets.

### Changed

- `composer.json` : `php >=8.4`, `ext-json`, `ext-openssl`, `firebase/php-jwt ^6.10 || ^7.0`,
  `guzzlehttp/guzzle ^7.8 || ^8.0`, `minimum-stability: stable`. `ext-xdebug` left `require-dev`. Installed with
  `composer require oihana/php-m2m`, 2.0.0 now ranks above the PHP 7.4 branch.
- Development : PHPUnit 13 (`phpunit.xml` migrated to the 13.4 schema : `recordTestRunHistory`, `resolveDependencies`),
  PHPStan 2 at level `max` on `src` and `tests` (`phpstan.neon`, `composer analyse`).
- `http_errors` is set off on every request, whatever the injected Guzzle client ; the token endpoint follows no
  redirection.
- A private key that cannot sign raises a `KeyfileInvalidException` instead of the JWT layer's `DomainException`.
- The documentation names the right grant (JWT bearer authorization grant, RFC 7523 §2.1), not `client_credentials`.

## [1.0.0] - 2026-05-13

### Added

- `oihana\m2m\M2MApiClient` — OIDC-compliant M2M HTTP client for APIs protected by JWT (RFC 7521 + RFC 7523 jwt-bearer flow).
  - Auto-sufficient keyfile resolution (`issuer`, `apiBaseUrl`, `scope` carried by the JSON, all overridable via constructor).
  - `fromKeyfile()` factory to load the keyfile JSON from disk in one line.
  - Verb helpers: `get()`, `post()`, `patch()`, `put()`, `delete()` returning the decoded JSON envelope.
  - Public `getToken()` to pre-warm the cache or feed the raw token to a third-party library.
  - Proactive in-memory token cache with `REFRESH_SAFETY_MARGIN` (60 s) before hard expiration.
  - Reactive one-shot retry on 401 with cache invalidation, then `KeyfileInvalidException` if the second token is also rejected.
  - Configurable token endpoint path via the `$tokenPath` constructor argument (defaults to `/oauth/v2/token`, Zitadel convention) — supports Auth0, Keycloak, and any RFC 7523-compliant IdP.
  - Extension hooks (`call`, `decodeResponse`, `doRequest`) marked `protected` for subclassing (instrumentation, custom headers, non-JSON envelopes).
- `oihana\m2m\exceptions\KeyfileInvalidException` — raised when the IdP refuses the JWT bearer assertion or when two consecutive 401 prove the keyfile is no longer accepted.
- Unit test suite for constructor contract, `fromKeyfile` factory, override semantics, and `tokenPath` configurability.
