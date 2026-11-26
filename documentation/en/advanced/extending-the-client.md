# Extending the client

`M2MApiClient` exposes a set of `protected` methods as **extension hooks** — subclass and override them to add per-request instrumentation, custom headers, non-JSON envelope handling or the error codes of another API, without rewriting the public verb methods.

> 💡 The examples below use the typed constants shipped with the library (`oihana\m2m\enums\*`, `oihana\m2m\files\FileMimeType`) and Guzzle's own `GuzzleHttp\RequestOptions` instead of magic strings — see [Tips & best practices](../tips.md) for the rationale and the full constant catalogue.

## Extension hooks

| Method                                                                                                  | Purpose                                                                                              |
|---------------------------------------------------------------------------------------------------------|------------------------------------------------------------------------------------------------------|
| `buildCacheKey() :string`                                                                               | Builds the key of the token in the shared cache. Override to add a prefix of your own application.  |
| `buildUrl( string $path ) :string`                                                                      | Builds the absolute URL of a path and checks that it stays on the API host. Override only to tighten the check ; always call `parent::buildUrl()`. |
| `call( string $method , string $path , ?array $body = null ) :array`                                    | The whole request cycle : URL, token, 401 retry, error mapping, decoding.                             |
| `doRequest( string $method , string $url , ?array $body , string $token ) :ResponseInterface`           | Sends one request with the Bearer. Inject extra headers (tenant, correlation, observability), time the call. |
| `decodeResponse( ResponseInterface $response ) :array`                                                  | Decodes the body of a **2xx** answer. Support non-JSON payloads, enforce a typed envelope, …         |
| `isFinalUnauthorized( ?string $reason ) :bool`                                                          | Says whether a `401` with this `reason` must NOT be retried. Defaults to `FINAL_UNAUTHORIZED_REASONS`. |
| `onCacheFailure( Throwable $error ) :void`                                                              | Receives every error of the shared cache, which the client swallows. Empty by default : override to log. |
| `readRetryAfter( ResponseInterface $response ) :?int`                                                   | Reads the `Retry-After` header (seconds or HTTP date) of an answer.                                  |
| `toApiResponseException( ResponseInterface $response ) :ApiResponseException`                           | Builds the exception of a non-2xx answer, reading `reason` and `details` (or `message`) from its JSON body. |

`ResponseInterface` is `Psr\Http\Message\ResponseInterface`. Two things to keep in mind :

- `doRequest()` receives the **absolute URL**, already checked by `buildUrl()` — send it as is, never rebuild it from the path.
- `decodeResponse()` only sees `2xx` answers : by the time it runs, `call()` has already turned every other status into an `ApiResponseException` (or a `KeyfileInvalidException` after two `401`).

All hooks are documented in PHPDoc on the class itself. Always call `parent::xxx()` unless you intentionally want to bypass the parent behaviour.

## Example 1 — request timing + correlation IDs

```php
use oihana\m2m\M2MApiClient;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

class TracingM2MClient extends M2MApiClient
{
    public function __construct
    (
        #[\SensitiveParameter]
        array                     $keyfile ,
        private LoggerInterface   $logger  ,
        ?string                   $issuer        = null ,
        ?string                   $apiBaseUrl    = null ,
        ?\GuzzleHttp\Client       $http          = null ,
        ?string                   $scope         = null ,
        ?string                   $tokenPath     = null ,
        bool                      $allowInsecure = false
    )
    {
        parent::__construct( $keyfile , $issuer , $apiBaseUrl , $http , $scope , $tokenPath , $allowInsecure ) ;
    }

    protected function doRequest( string $method , string $url , ?array $body , #[\SensitiveParameter] string $token ) :ResponseInterface
    {
        $correlationId = bin2hex( random_bytes( 8 ) ) ;
        $started       = microtime( true ) ;

        try
        {
            $response = parent::doRequest( $method , $url , $body , $token ) ;

            $this->logger->info
            (
                'M2M request' ,
                [
                    'method'         => $method ,
                    'url'            => $url ,
                    'status'         => $response->getStatusCode() ,
                    'correlation_id' => $correlationId ,
                    'duration_ms'    => ( microtime( true ) - $started ) * 1000 ,
                ]
            ) ;

            return $response ;
        }
        catch( \Throwable $e )
        {
            $this->logger->error
            (
                'M2M request failed' ,
                [
                    'method'         => $method ,
                    'url'            => $url ,
                    'correlation_id' => $correlationId ,
                    'error'          => $e->getMessage() ,
                ]
            ) ;
            throw $e ;
        }
    }
}
```

Never log `$token` : it is the access token. `doRequest()` is called for the API calls only, not for the token exchange — log the exchange with a Guzzle middleware (see [http-client-injection.md](http-client-injection.md)).

## Example 2 — inject a tenant header on every call

The parent's Guzzle client is `private`. To send the request yourself, keep your own reference to the client and hand the same one to the parent :

```php
use oihana\m2m\M2MApiClient;
use oihana\m2m\enums\AuthScheme;
use oihana\m2m\enums\HttpHeader;
use oihana\m2m\files\FileMimeType;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;

class TenantedM2MClient extends M2MApiClient
{
    public function __construct
    (
        #[\SensitiveParameter]
        array   $keyfile  ,
        string  $tenantId ,
        ?string $issuer        = null ,
        ?string $apiBaseUrl    = null ,
        ?Client $http          = null ,
        ?string $scope         = null ,
        ?string $tokenPath     = null ,
        bool    $allowInsecure = false
    )
    {
        $this->tenantId  = $tenantId ;
        $this->transport = $http ?? new Client
        (
            [
                RequestOptions::CONNECT_TIMEOUT => self::DEFAULT_CONNECT_TIMEOUT ,
                RequestOptions::TIMEOUT         => self::DEFAULT_TIMEOUT ,
                RequestOptions::VERIFY          => true ,
            ]
        ) ;

        parent::__construct( $keyfile , $issuer , $apiBaseUrl , $this->transport , $scope , $tokenPath , $allowInsecure ) ;
    }

    private string $tenantId ;

    private Client $transport ;

    protected function doRequest( string $method , string $url , ?array $body , #[\SensitiveParameter] string $token ) :ResponseInterface
    {
        $options =
        [
            RequestOptions::HEADERS =>
            [
                HttpHeader::AUTHORIZATION => AuthScheme::prefix( AuthScheme::BEARER ) . $token ,
                HttpHeader::ACCEPT        => FileMimeType::JSON ,
                'X-Tenant-Id'             => $this->tenantId ,    // application-specific header — no constant
            ] ,
            RequestOptions::HTTP_ERRORS => false ,                // ⚠️ keep it : call() reads the status itself
        ] ;

        if( $body !== null )
        {
            $options[ RequestOptions::JSON ] = $body ;
        }

        return $this->transport->request( $method , $url , $options ) ;
    }
}
```

> **Note on `http_errors`** : the parent's `doRequest()` sends every request with `http_errors => false`. An override that sends the request itself must do the same — otherwise Guzzle throws on the `401` before `call()` can retry it, and on every other error before `call()` can turn it into an `ApiResponseException`.

> **Alternative without subclassing** : a static header can also be added by a Guzzle `Middleware::mapRequest()` pushed on the handler stack of the injected client — see [http-client-injection.md](http-client-injection.md). Note that it then applies to the token exchange too.

## Example 3 — unwrap a typed envelope

Say the API wraps every successful answer in `{ "result": { … } }`. Override `decodeResponse()` to return the inner object and refuse a `2xx` that does not follow the envelope :

```php
use oihana\m2m\M2MApiClient;
use Psr\Http\Message\ResponseInterface;

class EnvelopeM2MClient extends M2MApiClient
{
    protected function decodeResponse( ResponseInterface $response ) :array
    {
        if( $response->getStatusCode() === 204 )
        {
            return [] ;
        }

        $envelope = parent::decodeResponse( $response ) ;

        if( !is_array( $envelope[ 'result' ] ?? null ) )
        {
            throw new \UnexpectedValueException( 'The API answered a 2xx without a `result` object.' ) ;
        }

        return $envelope[ 'result' ] ;
    }
}
```

No need to inspect the status for errors here : `decodeResponse()` only runs on `2xx` answers, so overriding it never interferes with the 401 retry nor with `ApiResponseException`.

## Example 4 — bypass or amend the 401 retry policy

For an endpoint where you'd rather see the 401 surfaced raw (e.g. an explicit `/auth/whoami` health check), declare every `401` final :

```php
use oihana\m2m\M2MApiClient;

class NoRetryM2MClient extends M2MApiClient
{
    protected function isFinalUnauthorized( ?string $reason ) :bool
    {
        return true ; // every 401 is thrown at once as an ApiResponseException, without a fresh exchange
    }
}
```

To keep the retry but recognise the codes of another API, add them to the default list :

```php
use oihana\m2m\M2MApiClient;

class AcmeM2MClient extends M2MApiClient
{
    protected function isFinalUnauthorized( ?string $reason ) :bool
    {
        return in_array( $reason , [ 'client_suspended' , 'contract_ended' ] , true )
            || parent::isFinalUnauthorized( $reason ) ;
    }
}
```

Prefer this hook to overriding `call()` : a `call()` override must still go through `buildUrl()`, and still turn every non-2xx answer into an exception through `toApiResponseException()`, or it would lose the guarantees of the parent.

## Example 5 — read the error body of another API

The default `toApiResponseException()` reads `reason` and `details` (or `message`) at the root of a JSON error body. For an API that answers `{ "error": { "code": "…", "message": "…" } }` :

```php
use oihana\m2m\M2MApiClient;
use oihana\m2m\exceptions\ApiResponseException;
use Psr\Http\Message\ResponseInterface;

class AcmeErrorsM2MClient extends M2MApiClient
{
    protected function toApiResponseException( ResponseInterface $response ) :ApiResponseException
    {
        $raw   = (string) $response->getBody() ;
        $data  = json_decode( $raw , true ) ;
        $error = is_array( $data ) && is_array( $data[ 'error' ] ?? null ) ? $data[ 'error' ] : [] ;

        return new ApiResponseException
        (
            $response->getStatusCode() ,
            is_string( $error[ 'code'    ] ?? null ) ? $error[ 'code'    ] : null ,
            is_string( $error[ 'message' ] ?? null ) ? $error[ 'message' ] : null ,
            $this->readRetryAfter( $response ) ,
            $raw
        ) ;
    }
}
```

The `reason` built here is also the one `isFinalUnauthorized()` receives for a `401`.

## Example 6 — log the failures of the shared cache

A failing shared cache never fails a call : the client swallows the error and performs an exchange instead. To keep that from staying silent, log what `onCacheFailure()` receives :

```php
use oihana\m2m\M2MApiClient;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

class LoggedCacheM2MClient extends M2MApiClient
{
    public function __construct( #[\SensitiveParameter] array $keyfile , CacheInterface $cache , private LoggerInterface $logger )
    {
        parent::__construct( $keyfile , cache : $cache ) ;
    }

    protected function onCacheFailure( \Throwable $error ) :void
    {
        $this->logger->warning( 'M2M token cache unavailable: ' . $error->getMessage() ) ;
    }
}
```

## Replacing the token exchange

`getToken()` is public and can be overridden — for another signing algorithm, extra claims, or another grant. Mind three constraints before doing so :

- **The parent's state is private** : the token cache, the Guzzle client, the keyfile, the issuer, the scope and the token path. Your subclass keeps its own copies, from its constructor arguments, and its own cache.
- **The shared cache belongs to the parent `getToken()`.** An override that does not call `parent::getToken()` neither reads nor writes it.
- **The 401 retry relies on the cache.** On a `401`, `call()` empties the parent's cache, then calls `getToken()` again. A subclass with its own cache must empty it too, or it hands the stale token back and the replay ends in a `KeyfileInvalidException`. The simplest place is `doRequest()` :

  ```php
  protected function doRequest( string $method , string $url , ?array $body , #[\SensitiveParameter] string $token ) :ResponseInterface
  {
      $response = parent::doRequest( $method , $url , $body , $token ) ;

      if( $response->getStatusCode() === 401 )
      {
          $this->forgetToken() ; // your own cache
      }

      return $response ;
  }
  ```

- **Keep the meaning of the exceptions**, so that the callers' `catch` blocks still work : `KeyfileInvalidException` when the IdP refuses the assertion, `IdentityProviderUnavailableException` when it cannot answer. Send the exchange with `allow_redirects => false` and `http_errors => false`, like the parent.

The constants of `oihana\m2m\schema` (`Keyfile`, `JwtClaim`, `JWTAlgorithm`, `TokenRequestField`, `TokenRequestValue`, `TokenResponseField`) cover the field names such an override needs.

## When NOT to subclass

For most use cases, prefer:

- **Guzzle middlewares** for cross-cutting HTTP concerns (logging, retry-on-5xx, telemetry) — see [http-client-injection.md](http-client-injection.md).
- **Constructor overrides** for per-environment tweaks (different `apiBaseUrl`, different `tokenPath`, different `scope`).

Subclass only when you need behaviour that depends on the `M2MApiClient` lifecycle (token cache, retry policy, response decoding, error mapping) — i.e. behaviour that pure HTTP middlewares cannot express.
