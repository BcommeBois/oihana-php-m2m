# HTTP client injection

`M2MApiClient` accepts a pre-configured Guzzle `Client` via the `$http` constructor argument. This is the cleanest way to inject **cross-cutting HTTP concerns** without subclassing — logging, retry-on-5xx, telemetry, custom TLS settings, proxy configuration, …

> 💡 The examples below use Guzzle's own `GuzzleHttp\RequestOptions` constants for option keys, and the constants shipped with the library (`oihana\m2m\enums\*`, `oihana\m2m\exceptions\*`) — no extra package. See [Tips & best practices](../tips.md) for the full catalogue.

## Default Guzzle client

When `$http` is omitted, the constructor builds a default Guzzle client :

```php
use GuzzleHttp\RequestOptions;
use oihana\m2m\M2MApiClient;

new \GuzzleHttp\Client
(
    [
        RequestOptions::CONNECT_TIMEOUT => M2MApiClient::DEFAULT_CONNECT_TIMEOUT , // 5 seconds to open the connection
        RequestOptions::TIMEOUT         => M2MApiClient::DEFAULT_TIMEOUT ,         // 15 seconds for the whole request
        RequestOptions::VERIFY          => true ,                                  // verify TLS certificates
    ]
) ;
```

These defaults are intentional :

- **`connect_timeout => 5`** and **`timeout => 15`** prevent indefinite hangs. Tune them on your own client to match your API's worst-case latency.
- **`verify => true`** matches Guzzle's default; mentioned here to make the security posture explicit.

## What the client sets on every request

Whatever client you inject, `M2MApiClient` sets a few options **per request**, which win over the client's defaults :

- **`http_errors => false`** on the token exchange and on every API call — the client reads the status itself (401 retry, `ApiResponseException`, `KeyfileInvalidException`, …). A client built with `http_errors => true` therefore works unchanged : you no longer need to turn it off yourself.
- **`allow_redirects => false`** on the token exchange — the signed assertion never leaves the identity provider host. A redirection answered by the IdP raises an `IdentityProviderUnavailableException`.
- The **`Authorization: Bearer …`** and **`Accept: application/json`** headers on every API call, plus the JSON body when the verb carries one.

Your client's other options (timeouts, proxy, handler stack, default headers, `allow_redirects` on API calls, …) apply as configured.

## Inject a custom Guzzle client

```php
use oihana\m2m\M2MApiClient;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;

$http = new Client
(
    [
        RequestOptions::CONNECT_TIMEOUT => 5 ,
        RequestOptions::TIMEOUT         => 30 ,
        RequestOptions::VERIFY          => true ,
        RequestOptions::PROXY           => 'http://corporate-proxy:8080' ,
        RequestOptions::HEADERS         =>
        [
            'User-Agent' => 'my-service/1.0 (+https://my-service.example.com)' ,
        ] ,
    ]
) ;

$client = M2MApiClient::fromKeyfile
(
    keyfilePath : '/secrets/m2m-keyfile.json' ,
    http        : $http
) ;
```

> An injected client replaces the default one entirely : set `connect_timeout` and `timeout` on it yourself, Guzzle's own defaults wait forever.

## Add a logging middleware

```php
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\MessageFormatter;
use GuzzleHttp\RequestOptions;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;

$logger = new Logger( 'm2m' ) ;
$logger->pushHandler( new StreamHandler( '/var/log/m2m.log' , Logger::INFO ) ) ;

$stack = HandlerStack::create() ;
$stack->push
(
    Middleware::log
    (
        $logger ,
        new MessageFormatter( '{method} {uri} → {code} ({res_header_content-length} bytes)' )
    )
) ;

$http = new Client
(
    [
        RequestOptions::CONNECT_TIMEOUT => 5 ,
        RequestOptions::TIMEOUT         => 15 ,
        RequestOptions::VERIFY          => true ,
        RequestOptions::HANDLER         => $stack ,
    ]
) ;

$client = M2MApiClient::fromKeyfile( '/secrets/m2m-keyfile.json' , http : $http ) ;
```

Every token exchange and every API call now lands in `/var/log/m2m.log`.

> 🔒 Keep the format away from `{request}`, `{req_body}` and `{req_headers}` : the token exchange body holds the signed assertion, and every API call carries the access token in its `Authorization` header.

## Add a retry-on-5xx middleware

```php
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\RequestOptions;
use oihana\m2m\exceptions\ApiResponseException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

$stack = HandlerStack::create() ;
$stack->push
(
    Middleware::retry
    (
        function( int $retries , RequestInterface $request , ?ResponseInterface $response = null , ?\Throwable $exception = null ) :bool
        {
            if( $retries >= 3 ) return false ;
            if( $response !== null && in_array( $response->getStatusCode() , ApiResponseException::RETRYABLE_STATUSES , true ) ) return true ;
            if( $exception instanceof \GuzzleHttp\Exception\ConnectException ) return true ;
            return false ;
        } ,
        function( int $retries ) :int
        {
            return 1000 * ( 2 ** $retries ) ; // 1s, 2s, 4s
        }
    )
) ;

$http = new Client
(
    [
        RequestOptions::CONNECT_TIMEOUT => 5 ,
        RequestOptions::TIMEOUT         => 15 ,
        RequestOptions::VERIFY          => true ,
        RequestOptions::HANDLER         => $stack ,
    ]
) ;

$client = M2MApiClient::fromKeyfile( '/secrets/m2m-keyfile.json' , http : $http ) ;
```

Now `429`, `502`, `503`, `504` and connection errors are retried with exponential backoff, before `M2MApiClient` sees the answer. The `M2MApiClient`'s 401 retry policy is layered on top — different concern, different retry budget. When the middleware gives up, the last answer surfaces as usual : an `ApiResponseException` for the API, an `IdentityProviderUnavailableException` for the token endpoint.

> The middleware retries every verb, `POST` included. If your API does not make `POST` idempotent, filter on `$request->getMethod()`.

## Add OpenTelemetry instrumentation

For end-to-end traces, push the OpenTelemetry Guzzle middleware (or any equivalent for your tracing library) onto the stack — every M2M request will then propagate the active trace context and emit a span.

The exact wiring depends on your OpenTelemetry SDK setup, but the pattern is the same as the logging / retry middlewares above : build the handler stack, push the middleware, pass `[ RequestOptions::HANDLER => $stack ]` in the Guzzle constructor, inject the client into `M2MApiClient`.

## Testing with a mock handler

The same injection point serves the unit tests : a Guzzle `MockHandler` answers the token exchange and the API calls without any network. This is how the library's own suite covers the token exchange path.

```php
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use oihana\m2m\M2MApiClient;

$mock = new MockHandler
([
    new Response( 200 , [] , json_encode( [ 'access_token' => 'test-token' , 'expires_in' => 3600 ] ) ) , // token endpoint
    new Response( 200 , [] , json_encode( [ 'id' => 42 , 'name' => 'Model A widget' ] ) ) ,              // GET /widgets/42
]) ;

$client = new M2MApiClient
(
    keyfile : $keyfile , // a test keyfile, its key generated by the test
    http    : new Client( [ RequestOptions::HANDLER => HandlerStack::create( $mock ) ] )
) ;

$widget = $client->get( '/widgets/42' ) ;
```

The private key must still be a real RSA key — the assertion is signed before the mock answers. Generate a throwaway one in the test (`openssl_pkey_new()`), never commit one.

## Why inject vs subclass ?

| Concern                                | Inject Guzzle middleware | Subclass `M2MApiClient` |
|----------------------------------------|--------------------------|-------------------------|
| Logging, telemetry, retry-on-5xx       | ✅                        | ❌ (overkill)            |
| TLS config, proxy, user-agent          | ✅                        | ❌ (overkill)            |
| Per-call correlation IDs               | ✅ (via middleware)       | ✅ (via `doRequest`)     |
| Tenant header / multi-tenancy          | Both work                | ✅ (cleaner if stateful) |
| Bypass / amend the 401 retry policy    | ❌ (HTTP-only concern)    | ✅ (`isFinalUnauthorized`) |
| Recognise another API's error codes    | ❌                        | ✅ (`toApiResponseException`) |
| Custom token cache (e.g. Redis)        | ❌                        | ✅ (with care — see [extending-the-client.md](extending-the-client.md#replacing-the-token-exchange)) |

Rule of thumb : if the concern stays at the HTTP layer, inject a middleware. If it touches the M2MApiClient lifecycle, subclass.
