# Error handling

Every failure `M2MApiClient` raises on purpose extends `oihana\m2m\exceptions\M2MException`. Catch the root to handle
everything at once, or one of its children to react to a single cause.

## Exception catalogue

| Exception | When it is raised | Recommended action |
|---|---|---|
| `KeyfileInvalidException` | The identity provider **refuses** the JWT bearer assertion (a `4xx` at the token endpoint : key revoked, expired or unknown), the private key **cannot sign**, or the API answers `401` twice in a row with two distinct fresh tokens. | Ask for a fresh keyfile. Retrying with the same one does not help. |
| `IdentityProviderUnavailableException` | The identity provider **could not give an answer** : network failure, `5xx`, `429`, a redirection, or a `200` without access token. `getStatusCode()` (or `null` when unreachable) and `getRetryAfter()`. | Retry later, after `getRetryAfter()` seconds when given. **The keyfile is not at fault** : do not ask for a new one. |
| `ApiResponseException` | The resource API answered **anything else than a `2xx`** : a refusal, a missing resource, an invalid request, a rate limit, a failure, a JSON error body or an HTML page. | Read `getStatusCode()` and `getReason()`, then see the table below. `isRetryable()` tells whether a new attempt may succeed. |
| `GuzzleHttp\Exception\GuzzleException` | A network failure while calling the **resource API** (DNS, timeout, TLS handshake, …). Not wrapped. | Retry with backoff. If it persists, check the connectivity and the health of the API. |
| `InvalidArgumentException` | A request path that could leave the API host (it must start with a single `/`), or an `issuer` / `apiBaseUrl` that is not an absolute `https://` URL. Raised **before** anything is sent. | Fix the calling code or the configuration. |
| `RuntimeException` | The keyfile is malformed at construction (missing `key`, `keyId`, or both `userId` / `clientId` ; unresolvable `issuer` / `apiBaseUrl`), or `fromKeyfile()` cannot read the file. | Fix the keyfile or supply the missing field through the constructor. |

## `ApiResponseException` in detail

When the API answers a JSON error body, the exception keeps two of its fields :

| Method | What it returns |
|---|---|
| `getStatusCode()` | The HTTP status (`401`, `403`, `404`, `503`, …). |
| `getReason()` | The `reason` field of the body : a **stable code**, the value to route on. `null` when the body has none. |
| `getDetails()` | The `details` field (or `message` when `details` is missing) : a human-readable explanation that may change without notice. |
| `getRetryAfter()` | The `Retry-After` header, in seconds, or `null`. |
| `getBody()` | The raw body, as received (a JSON error body, an HTML page, or nothing). |
| `isRetryable()` | `true` for `429`, `502`, `503`, `504` : the same request may succeed later. `false` for a refusal or an invalid request. |

What a status usually means, and what to do :

| Status | Meaning | Action |
|---|---|---|
| `400` | The request is invalid (a parameter out of range, for instance). | Fix the request ; `getDetails()` says what is wrong. |
| `401` with a reason (e.g. `service_inactive`, `service_expired`, `account_disabled`) | The API refuses the M2M identity itself : it is disabled, expired, or its owner is. A fresh token would not change it, so the client does **not** retry. | Contact the API administrator : the service must be enabled again or renewed. |
| `403` | The identity is known but not allowed : a missing permission, or a client address that is not allowed. | Check the permissions granted to the service, or the address you call from. |
| `404` | The resource does not exist. | Check the path or the identifier. |
| `429` | Too many requests. | Wait `getRetryAfter()` seconds. |
| `502`, `503`, `504` | The API or its gateway is unavailable for now. | Retry later, after `getRetryAfter()` seconds when given. |
| `500` | An error in the API. | Report it to the API administrator, with the time of the call. |

The reason codes depend on the API you call : ask its administrator for its list.

## Defensive call pattern

```php
use oihana\m2m\M2MApiClient;
use oihana\m2m\exceptions\ApiResponseException;
use oihana\m2m\exceptions\IdentityProviderUnavailableException;
use oihana\m2m\exceptions\KeyfileInvalidException;
use GuzzleHttp\Exception\GuzzleException;

try
{
    $client  = M2MApiClient::fromKeyfile( '/secrets/m2m-keyfile.json' ) ;
    $widgets = $client->get( '/widgets?limit=100' ) ;
}
catch( ApiResponseException $e )
{
    if( $e->isRetryable() )
    {
        // 429 / 502 / 503 / 504 : schedule a retry after $e->getRetryAfter() seconds.
    }
    else
    {
        // A refusal or an invalid request : retrying gives the same answer.
        $logger->error( 'M2M call refused' , [ 'status' => $e->getStatusCode() , 'reason' => $e->getReason() , 'details' => $e->getDetails() ] ) ;
    }
}
catch( IdentityProviderUnavailableException $e )
{
    // The identity provider is down : retry later. The keyfile is fine.
    $logger->warning( 'Identity provider unavailable' , [ 'status' => $e->getStatusCode() , 'retryAfter' => $e->getRetryAfter() ] ) ;
}
catch( KeyfileInvalidException $e )
{
    // Operator action required : the keyfile is refused.
    $logger->critical( 'M2M keyfile refused' , [ 'error' => $e->getMessage() ] ) ;
    throw $e ;
}
catch( GuzzleException $e )
{
    // Network failure with the API : retry with backoff.
    $logger->warning( 'M2M network failure' , [ 'error' => $e->getMessage() ] ) ;
}
```

## Why retry a `401` once, and not always ?

The retry policy distinguishes a **stale token** from a **refused identity** and from a **dead keyfile** :

- **A `401` without a final reason → cache invalidation, fresh exchange, replay.** The most common case is a token that
  expired faster than the safety margin predicted. A fresh exchange almost always succeeds.
- **A `401` whose `reason` is final → `ApiResponseException` at once.** The API refuses the identity itself (disabled,
  expired) : a new token would be refused the same way. The list is `M2MApiClient::FINAL_UNAUTHORIZED_REASONS` ;
  override `isFinalUnauthorized()` to recognize the codes of another API.
- **Two `401` in a row with two distinct fresh tokens → `KeyfileInvalidException`.** The previous `ApiResponseException`
  is kept as `getPrevious()`.

## What changed in 2.0

In 1.x, any status other than `401` came back as a decoded array — often empty — without its status code, and a
failure of the identity provider was reported as an invalid keyfile. See [upgrading.md](upgrading.md).
