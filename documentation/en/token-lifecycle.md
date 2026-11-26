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

The cached token is reused for every call until **`REFRESH_SAFETY_MARGIN` seconds before its hard expiration** (default: 60 s). The cache lives in memory, in the client instance : two instances, or two PHP processes, each perform their own exchange.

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
  1. Invalidates the cached token (`cachedToken = null`, `cachedExpiresAt = 0`).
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
| `M2MApiClient::CLOCK_SKEW_SECONDS`        | `5`                  | Seconds the `iat` of the assertion is set in the past.                   |
| `M2MApiClient::DEFAULT_TOKEN_TTL`         | `3600`               | Fallback TTL when the IdP omits `expires_in` in its response.            |
| `M2MApiClient::REFRESH_SAFETY_MARGIN`     | `60`                 | Refresh the cached token this many seconds before its hard expiration.   |
| `M2MApiClient::DEFAULT_TOKEN_PATH`        | `/oauth/v2/token`    | Default token endpoint path on the issuer host (Zitadel convention).     |
| `M2MApiClient::DEFAULT_CONNECT_TIMEOUT`   | `5`                  | Seconds allowed to open a connection, in the default Guzzle client.      |
| `M2MApiClient::DEFAULT_TIMEOUT`           | `15`                 | Seconds allowed for a whole request, in the default Guzzle client.       |
| `M2MApiClient::FINAL_UNAUTHORIZED_REASONS`| `account_disabled`, `service_expired`, `service_inactive` | `401` reasons that are never retried.  |
| `ApiResponseException::RETRYABLE_STATUSES`| `429`, `502`, `503`, `504` | Statuses for which `isRetryable()` returns `true`.                 |
