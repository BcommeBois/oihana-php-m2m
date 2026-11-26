# Upgrading from 1.x to 2.0

> **From 2.0 to 2.1 : nothing to do.** 2.1 adds an optional shared cache of the access token (the `cache` argument
> of the constructor and of `fromKeyfile()`), for web applications that build a client at each request. Without it,
> the client behaves exactly as in 2.0. See [token-lifecycle.md](token-lifecycle.md#sharing-the-token-between-processes).

2.0 changes how failures are reported, and trims the dependencies. Most callers only need to update their `catch`
blocks.

## 1. Install

```shell
composer require oihana/php-m2m:^2.0
```

The library no longer depends on `oihana/php-enums`, `oihana/php-files` nor `oihana/php-schema` : it installs in a
project with `minimum-stability: stable`, and needs only `ext-json`, `ext-openssl`, `firebase/php-jwt` (`^6.10` or
`^7.0`) and `guzzlehttp/guzzle` (`^7.8` or `^8.0`).

If your code imported constants from those packages **through** this library (for instance
`xyz\oihana\schema\auth\Keyfile`), either require them yourself, or use the library's own constants :
`oihana\m2m\schema\Keyfile`, `oihana\m2m\schema\JwtClaim`, `oihana\m2m\enums\HttpHeader`, …

## 2. A status other than `2xx` now throws

| 1.x | 2.0 |
|---|---|
| A `403`, `404`, `500` or `503` came back as the decoded body — often `[]` — without its status. | `ApiResponseException`, with `getStatusCode()`, `getReason()`, `getDetails()`, `getRetryAfter()`, `isRetryable()`. |
| An HTML error page came back as `[]`. | `ApiResponseException`, the page in `getBody()`. |

If your code tested the returned array for an error, catch `ApiResponseException` instead :

```php
// 1.x
$response = $client->get( '/widgets/42' ) ;
if( $response === [] ) { /* error or empty ? */ }

// 2.0
try
{
    $widget = $client->get( '/widgets/42' ) ;
}
catch( ApiResponseException $e )
{
    if( $e->getStatusCode() === 404 ) { /* not found */ }
}
```

## 3. A failure of the identity provider is no longer an invalid keyfile

| Cause | 1.x | 2.0 |
|---|---|---|
| The identity provider refuses the assertion (`4xx`) | `KeyfileInvalidException` | `KeyfileInvalidException` |
| The identity provider is unreachable, answers `5xx`, `429`, a redirection, or no token | `KeyfileInvalidException` | `IdentityProviderUnavailableException` |
| The private key cannot sign | `DomainException` from the JWT layer | `KeyfileInvalidException` |

All three extend `M2MException` : catch it to keep a single handler.

## 4. Some `401` are no longer retried

A `401` whose `reason` says the identity itself is refused (`service_inactive`, `service_expired`, `account_disabled`)
now raises `ApiResponseException` at once, instead of a useless new exchange followed by `KeyfileInvalidException`.

## 5. Stricter transport

- `issuer` and `apiBaseUrl` must be `https://`. For a local test against `http://localhost`, pass
  `allowInsecure : true` — never in production.
- A request path must start with a single `/` : `get( 'widgets' )` or `get( '//host/x' )` now throw
  `InvalidArgumentException`.
- The token endpoint follows no redirection.

## 6. Subclasses

| Hook | 1.x | 2.0 |
|---|---|---|
| `doRequest()` | `( string $method , string $path , ?array $body , string $token ) : GuzzleHttp\Psr7\Response` | `( string $method , string $url , ?array $body , string $token ) : Psr\Http\Message\ResponseInterface` — receives the absolute URL, already checked |
| `decodeResponse()` | called for every status | called for `2xx` only ; takes a `ResponseInterface` |
| new | — | `buildUrl()`, `isFinalUnauthorized()`, `readRetryAfter()`, `toApiResponseException()` |

## 7. Secrets

`var_dump()` and `print_r()` of a client now show `***` in place of the private key and the token, and `serialize()`
throws a `LogicException`. If you cached a client by serializing it, build it again from the keyfile instead.
