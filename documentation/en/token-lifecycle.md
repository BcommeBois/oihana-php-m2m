# Token lifecycle

`M2MApiClient` handles token acquisition, caching, refresh, and 401 retry transparently. This page documents the exact sequence so you can debug edge cases or build expectations for capacity / observability.

## End-to-end sequence

```
Consumer code                M2MApiClient                  Identity Provider           Resource API
     │                            │                              │                          │
     │  ── get('/widgets') ────▶  │                              │                          │
     │                            │ buildUrl('/widgets')         │                          │
     │                            │ ── getToken() ──┐            │                          │
     │                            │                 │            │                          │
     │                            │ cache miss?     │            │                          │
     │                            │                 ▼            │                          │
     │                            │  sign JWT bearer assertion   │                          │
     │                            │ ── POST {issuer}{tokenPath} ▶                           │
     │                            │                              │                          │
     │                            │ ◀───────── 200 + access_token + expires_in ─────────────│
     │                            │ cache token + cachedExpiresAt                           │
     │                            │ ── doRequest(GET {apiBaseUrl}/widgets, Bearer ──────▶   │
     │                            │                                                         │
     │                            │ ◀────────── 200 + JSON body ──────────────────────────  │
     │  ◀──── decoded array ───── │                                                         │
```

With a [shared cache](#sharing-the-token-between-processes), `getToken()` looks there before exchanging, and writes the exchanged token there.

`buildUrl()` runs first : the path must start with a single `/`, and the resulting URL must keep the scheme, the host and the port of `apiBaseUrl`. Otherwise an `InvalidArgumentException` is thrown before any token is requested or any request is sent.

## The token exchange

The client implements the JWT bearer authorization grant (`grant_type=urn:ietf:params:oauth:grant-type:jwt-bearer`, [RFC 7523 §2.1](https://datatracker.ietf.org/doc/html/rfc7523#section-2.1)). It POSTs a form-encoded body with `grant_type`, `scope` and `assertion` to `{issuer}{tokenPath}`.

The assertion is an RS256 JWT signed with the keyfile's private key, its `kid` header set to `keyId` :

| Claim | Value                                                                                         |
|-------|-----------------------------------------------------------------------------------------------|
| `iss` | `userId` when present, `clientId` otherwise.                                                  |
| `sub` | Same as `iss`.                                                                                |
| `aud` | The resolved `issuer` URL.                                                                    |
| `iat` | Now minus `CLOCK_SKEW_SECONDS` (5 s), so a client clock slightly ahead of the IdP's is not refused. |
| `exp` | Now plus `ASSERTION_TTL_SECONDS` (60 s).                                                      |

The token endpoint request follows **no redirection** (`allow_redirects => false`) : the signed assertion never leaves the identity provider host. The IdP answer is read as follows :

| IdP answer                                          | Outcome                                                        |
|-----------------------------------------------------|----------------------------------------------------------------|
| `200` with an `access_token`                        | Token cached with its `expires_in` (`DEFAULT_TOKEN_TTL` when missing). |
| `200` without an `access_token`                     | `IdentityProviderUnavailableException`.                        |
| `3xx` (redirection), `429`, `5xx`                   | `IdentityProviderUnavailableException`, with `getStatusCode()` and `getRetryAfter()`. |
| Unreachable (DNS, TLS, timeout)                     | `IdentityProviderUnavailableException`, the Guzzle error as `previous`. |
| Any other status (`400`, `401`, `403`, …)           | `KeyfileInvalidException` — the IdP refuses the assertion.     |
| The private key cannot sign                         | `KeyfileInvalidException`, before anything is sent.            |

## Proactive refresh

The cached token is reused for every call until **`REFRESH_SAFETY_MARGIN` seconds before its hard expiration** (default: 60 s). The cache lives in memory, in the client instance : two instances, or two PHP processes, each perform their own exchange — unless they share a cache, see below.

Concretely, if the IdP returns `expires_in: 3600`, the cache is valid for ~3540 seconds (59 minutes), then the next call triggers a fresh exchange.

```php
// First call: cache miss → IdP exchange + API call
$client->get( '/widgets' ) ;

// Subsequent calls within the cache window: API call only
$client->get( '/widgets' ) ;
$client->get( '/widgets' ) ;
// …

// Just before expiration: cache miss → IdP exchange + API call
$client->get( '/widgets' ) ;
```

The 60-second safety margin protects against clock drift between the consumer host and the IdP. Keep the system clocks synchronised (NTP) : the margin is a class constant read through `self::`, so a subclass cannot change it.

## Sharing the token between processes

The memory of a client is enough for a scheduled job : one process, many calls, one token. It is not for a web application under PHP-FPM, where each request builds a new client and loses it at the end : **every request would perform its own exchange** — one more round-trip to the IdP per call, and an IdP that may answer `429` under a burst.

Give the client a [PSR-16](https://www.php-fig.org/psr/psr-16/) cache shared by the processes of the application, through the optional `cache` argument of the constructor or of `fromKeyfile()` :

```php
use oihana\m2m\M2MApiClient ;
use Symfony\Component\Cache\Adapter\ApcuAdapter ;
use Symfony\Component\Cache\Psr16Cache ;

$client = M2MApiClient::fromKeyfile
(
    '/etc/acme/keyfile.json' ,
    cache : new Psr16Cache( new ApcuAdapter( 'm2m' ) )
) ;
```

Any PSR-16 implementation works (`symfony/cache`, `laminas/laminas-cache`, `matthiasmullie/scrapbook`, …), `psr/simple-cache` 1, 2 or 3. `getToken()` then :

1. returns the token in memory when it is still valid ;
2. otherwise reads the shared cache : a readable entry, valid beyond the safety margin, is taken back in memory and returned — **no exchange** ;
3. otherwise performs the exchange, keeps the token in memory **and** writes it in the cache.

The entry holds the token and its expiration (`oihana\m2m\schema\CachedTokenField`), and lives until `REFRESH_SAFETY_MARGIN` seconds before that expiration : the cache drops it when the client would renew it. A token living less than the margin is not written. An unreadable entry is ignored, and replaced by the next exchange.

The key of the entry is derived from what identifies the token — the token endpoint, the key id, the account and the scope : two keyfiles, or one keyfile with two scopes, never share an entry. It reads `oihana.m2m.` followed by 32 hexadecimal characters, holds no secret, and fits the 64 characters every PSR-16 cache accepts. Override `buildCacheKey()` to add a prefix of your own.

**A failing cache never fails a call.** An error at the reading, the writing or the deletion of the entry is swallowed : the client goes on as without cache. Each error reaches the `onCacheFailure( Throwable $error )` hook, empty by default — override it to log, see [advanced/extending-the-client.md](advanced/extending-the-client.md).

> 🔒 **The shared cache holds the access token in clear.** Whoever reads it can call the API, with the rights of the M2M identity, until the token expires. Use a cache **private to the server** — APCu, files readable by the application user only, a Redis or a Memcached protected by a password or reachable from the host only — **never a cache shared** with other applications or other tenants. Encrypting the entry would not help : the encryption key would sit next to the cache.

Several processes that need a token at the same second each perform an exchange, and the last one written wins : a few exchanges per token lifetime, no lock (PSR-16 has none).

## Reactive 401 retry

Even with proactive refresh, a cached token may be rejected by the resource API for several reasons:

- **Server-side key rotation** — the administrator rotated the M2M key and the previous one is now invalid.
- **Service deactivation / deletion** — the M2M service was disabled or deleted (when the API names that cause with a final `reason`, there is no retry — see below).
- **Premature revocation** — the token was explicitly revoked at the IdP (e.g. compromise response).
- **Clock drift** — the resource API's `iat`/`exp` validation is stricter than the consumer's safety margin.
- **IdP hiccup** — the IdP issued a token but its session-store replication is lagging.

When the resource API returns **HTTP 401**, `M2MApiClient` first reads the `reason` of the JSON error body :

- When the `reason` is one of `M2MApiClient::FINAL_UNAUTHORIZED_REASONS` (`account_disabled`, `service_expired`, `service_inactive`), the API refuses the M2M identity itself and a fresh token would not change anything. An `ApiResponseException` carrying that reason is thrown at once — no new exchange.
- Otherwise, the client :
  1. Invalidates the cached token (`cachedToken = null`, `cachedExpiresAt = 0`), and deletes it from the shared cache, if any — otherwise the next process would take the refused token back.
  2. Calls `getToken()` again — this performs **one** fresh exchange against the IdP.
  3. Replays the original request with the freshly obtained Bearer.

If the replay also returns **HTTP 401** (and its `reason` is not final), the keyfile itself is no longer accepted : two distinct fresh tokens were refused in a row. A `KeyfileInvalidException` is thrown, the second `ApiResponseException` as its `previous`, so the operator can react (ask the API administrator for a fresh keyfile).

These three codes are no OAuth2 standard : they are the library's defaults. To recognise the codes of another API, override the protected `isFinalUnauthorized( ?string $reason ) :bool` hook — see [advanced/extending-the-client.md](advanced/extending-the-client.md).

## What does NOT trigger a refresh

Only HTTP 401 triggers the refresh-and-retry. Every request to the API is sent with `http_errors => false`, whatever the injected Guzzle client was built with : the client reads the status itself. The other outcomes :

| Outcome                         | Behaviour                                                                                          |
|---------------------------------|----------------------------------------------------------------------------------------------------|
| HTTP 2xx                        | Decoded JSON envelope returned to the caller (an empty array when the body is not a JSON object).  |
| HTTP 3xx                        | Followed or not according to the Guzzle client's `allow_redirects` setting ; an answer that is still not a 2xx raises `ApiResponseException`. |
| HTTP 4xx (non-401)              | `ApiResponseException` — `getStatusCode()`, `getReason()`, `getDetails()`, `getBody()`.            |
| HTTP 429, 502, 503, 504         | `ApiResponseException` with `isRetryable()` true and `getRetryAfter()` read from `Retry-After`. The caller decides when to retry. |
| HTTP 500 and other 5xx          | `ApiResponseException`, `isRetryable()` false.                                                     |
| HTTP 401 with a final `reason`  | `ApiResponseException` thrown at once (see above).                                                 |
| Network error on the API call   | Guzzle's `GuzzleException` thrown (timeout, DNS failure, TLS handshake failure, …).                |
| IdP refused at exchange         | `KeyfileInvalidException` thrown immediately (no retry — a re-exchange would fail too).            |
| IdP unavailable at exchange     | `IdentityProviderUnavailableException` thrown immediately — the keyfile is not at fault.           |

This separation is intentional : a refresh-and-retry on 5xx or 403 would mask the real failure and waste an IdP round-trip.

## Observability hooks

To log every token exchange (or every API call), inject a Guzzle client with a logging middleware and use it for both — see [advanced/http-client-injection.md](advanced/http-client-injection.md).

For per-request timing, subclass `M2MApiClient` and override `doRequest()` — see [advanced/extending-the-client.md](advanced/extending-the-client.md).

## Related constants

| Constant                                  | Default              | Purpose                                                                  |
|-------------------------------------------|----------------------|--------------------------------------------------------------------------|
| `M2MApiClient::ASSERTION_TTL_SECONDS`     | `60`                 | Lifetime of the JWT bearer assertion sent to the token endpoint.         |
| `M2MApiClient::CACHE_KEY_PREFIX`          | `oihana.m2m.`        | Prefix of the key of the token in the shared cache.                      |
| `M2MApiClient::CACHE_KEY_HASH_LENGTH`     | `32`                 | Hexadecimal characters of the sha256 digest kept in that key.            |
| `M2MApiClient::CLOCK_SKEW_SECONDS`        | `5`                  | Seconds the `iat` of the assertion is set in the past.                   |
| `M2MApiClient::DEFAULT_TOKEN_TTL`         | `3600`               | Fallback TTL when the IdP omits `expires_in` in its response.            |
| `M2MApiClient::REFRESH_SAFETY_MARGIN`     | `60`                 | Refresh the cached token this many seconds before its hard expiration.   |
| `M2MApiClient::DEFAULT_TOKEN_PATH`        | `/oauth/v2/token`    | Default token endpoint path on the issuer host (Zitadel convention).     |
| `M2MApiClient::DEFAULT_CONNECT_TIMEOUT`   | `5`                  | Seconds allowed to open a connection, in the default Guzzle client.      |
| `M2MApiClient::DEFAULT_TIMEOUT`           | `15`                 | Seconds allowed for a whole request, in the default Guzzle client.       |
| `M2MApiClient::FINAL_UNAUTHORIZED_REASONS`| `account_disabled`, `service_expired`, `service_inactive` | `401` reasons that are never retried.  |
| `ApiResponseException::RETRYABLE_STATUSES`| `429`, `502`, `503`, `504` | Statuses for which `isRetryable()` returns `true`.                 |
