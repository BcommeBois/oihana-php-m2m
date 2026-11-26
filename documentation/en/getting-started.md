# Getting started

This guide walks you from a fresh `composer require` to a successful authenticated API call in under 2 minutes.

## Prerequisites

- **PHP 8.4+** with the `json` and `openssl` extensions enabled (both usually are by default).
- **Composer** installed locally.
- A **keyfile JSON** for an M2M service account, obtained from the API administrator. See [keyfile-format.md](keyfile-format.md) for the schema.
- The API's **base URL**, the IdP's **issuer URL**, and the requested **OAuth2 scope**. Modern keyfiles already carry these — you only need them if you're working with a legacy keyfile or want to override at runtime.

The library pulls in two packages : `firebase/php-jwt` (to sign the assertion) and `guzzlehttp/guzzle` (to talk HTTP), plus the PSR-16 interfaces (`psr/simple-cache`) for the optional shared cache.

## Step 1 — Install

```shell
composer require oihana/php-m2m:^2.0
```

Upgrading from a 1.x release ? See [upgrading.md](upgrading.md).

## Step 2 — Place the keyfile securely

Save the keyfile JSON outside your version-controlled tree, with restrictive file permissions:

```shell
mkdir -p /etc/my-service/secrets
mv ~/Downloads/m2m-keyfile.json /etc/my-service/secrets/m2m-keyfile.json
chmod 600 /etc/my-service/secrets/m2m-keyfile.json
```

In containerised deployments, mount the keyfile as a read-only secret (Kubernetes `Secret`, Docker swarm secret, AWS Secrets Manager, Vault, …) — never bake it into the image.

## Step 3 — Build the client

```php
<?php

use oihana\m2m\M2MApiClient;

$client = M2MApiClient::fromKeyfile( '/etc/my-service/secrets/m2m-keyfile.json' ) ;
```

The factory reads the JSON, validates required fields (`key`, `keyId`, and one of `userId` / `clientId`), and resolves `issuer` / `apiBaseUrl` / `scope` from the keyfile contents.

Both `issuer` and `apiBaseUrl` must be absolute `https://` URLs : anything else throws an `InvalidArgumentException` at construction, before any request is sent.

## Step 4 — Call the API

```php
// GET — list resources
$widgets = $client->get( '/widgets' ) ;

// POST — create a resource
$created = $client->post( '/widgets' , [ 'name' => 'Model A widget' , 'price' => 9.99 ] ) ;

// PATCH — partial update
$updated = $client->patch( '/widgets/42' , [ 'price' => 12.50 ] ) ;

// PUT — full replace
$replaced = $client->put( '/widgets/42' , [ 'name' => 'Model B widget' , 'price' => 14.00 ] ) ;

// DELETE — remove a resource
$client->delete( '/widgets/42' ) ;
```

All verbs return the **decoded JSON envelope** of a `2xx` answer as an associative `array<string, mixed>`. An empty array is returned when the body is not a JSON object (e.g. for `204 No Content` responses). Any answer that is not a `2xx` throws an `ApiResponseException` — see step 5.

A path must start with a single `/` and hold no backslash (`/widgets`, not `widgets`, `//other-host/…` or `https://…`). The client refuses any other form with an `InvalidArgumentException` before attaching the Bearer, so the token never leaves the API host.

## Step 5 — Handle errors

Every failure the client raises on purpose extends `oihana\m2m\exceptions\M2MException`. Catch the three concrete classes to tell a dead keyfile from an identity provider outage and from an API refusal :

```php
use oihana\m2m\exceptions\ApiResponseException;
use oihana\m2m\exceptions\IdentityProviderUnavailableException;
use oihana\m2m\exceptions\KeyfileInvalidException;
use GuzzleHttp\Exception\GuzzleException;

try
{
    $widgets = $client->get( '/widgets' ) ;
}
catch( KeyfileInvalidException $e )
{
    // The keyfile is refused : the IdP answered a 4xx to the assertion, the private key
    // cannot sign, or the API refused two distinct fresh tokens in a row.
    // Action : ask the API administrator for a fresh keyfile.
    error_log( 'M2M keyfile invalid: ' . $e->getMessage() ) ;
}
catch( IdentityProviderUnavailableException $e )
{
    // The IdP is unreachable, answered a 5xx / 429 / redirection, or a 200 without token.
    // The keyfile is NOT at fault. Action : retry later, after getRetryAfter() seconds when known.
    error_log( 'M2M identity provider unavailable: ' . $e->getMessage() ) ;
}
catch( ApiResponseException $e )
{
    // The API answered something else than a 2xx : 403, 404, 422, 5xx, …
    // getStatusCode(), getReason() and getDetails() say why ; isRetryable() is true for 429 / 502 / 503 / 504.
    error_log( 'M2M API refusal: ' . $e->getMessage() ) ;
}
catch( GuzzleException $e )
{
    // Network failure on the API call (DNS, TLS, timeout). Retry later.
    error_log( 'M2M network failure: ' . $e->getMessage() ) ;
}
```

See [error-handling.md](error-handling.md) for the full exception catalogue.

## Step 6 — (Optional) Override fields at construction

For local testing, point a staging keyfile at a different API:

```php
$client = M2MApiClient::fromKeyfile
(
    keyfilePath   : '/etc/my-service/secrets/staging-keyfile.json' ,
    apiBaseUrl    : 'http://localhost:8000' ,
    allowInsecure : true    // 🚨 local tests only — never in production
) ;
```

Same syntax for `$issuer`, `$scope`, `$tokenPath`, and `$http` (a pre-configured Guzzle client).

`allowInsecure : true` is required as soon as the issuer or the API base URL is an `http://` URL. Never set it in production : the signed assertion and the access token would travel in clear.

## Step 7 — (Optional) Pre-warm the token cache

Useful for smoke tests, health checks, or to validate the IdP exchange in isolation from any API call:

```php
$accessToken = $client->getToken() ;  // performs the token exchange (or returns the cached one)
```

The returned token can also be fed to a third-party HTTP library if you need a one-off call outside `M2MApiClient`.

## Step 8 — (Optional) Share the token between processes

A scheduled job (one process, many calls) needs nothing more : the client reuses its token for ~59 minutes. A **web application** under PHP-FPM builds a new client at each request : without a shared cache, every request performs its own token exchange. Pass a PSR-16 cache private to the server :

```php
use Symfony\Component\Cache\Adapter\ApcuAdapter ;
use Symfony\Component\Cache\Psr16Cache ;

$client = M2MApiClient::fromKeyfile
(
    '/etc/acme/keyfile.json' ,
    cache : new Psr16Cache( new ApcuAdapter( 'm2m' ) )
) ;
```

The cache holds the access token in clear : never a cache shared with other applications. See [token-lifecycle.md](token-lifecycle.md#sharing-the-token-between-processes).

## Keep the client out of logs and caches

The client holds a private key and, once warmed, an access token. It protects them on its own :

- `var_dump()` and `print_r()` show `***` (`M2MApiClient::MASK`) in place of the private key and of the cached token ;
- the keyfile argument carries `#[\SensitiveParameter]`, so it does not appear in stack traces ;
- `serialize()` throws a `LogicException` — do not put the client in a session or a cache, build it again where you need it ; to keep the token between requests, pass a shared cache (step 8).

## Next steps

- Learn the full [keyfile schema](keyfile-format.md).
- Understand the [token lifecycle](token-lifecycle.md) (cache window + 401 retry policy).
- Adapt the client to your IdP — see [non-Zitadel identity providers](advanced/non-zitadel-idps.md).
- Add observability — see [HTTP client injection](advanced/http-client-injection.md) for Guzzle middlewares.
