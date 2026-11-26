# Tips & best practices

`oihana/php-m2m` ships the **typed constants** it needs for every HTTP / OAuth2 / JWT / MIME magic string it uses — no extra package. Guzzle itself provides the option keys, in `GuzzleHttp\RequestOptions`.

Use them in your own subclasses, custom Guzzle configurations, and middlewares to keep your code self-documenting, type-safe, and refactor-friendly.

[`oihana/php-enums`](https://github.com/BcommeBois/oihana-php-enums), [`oihana/php-files`](https://github.com/BcommeBois/oihana-php-files) and [`oihana/php-schema`](https://github.com/BcommeBois/oihana-php-schema) remain available as **optional** packages, for a broader catalogue (every HTTP header, every status code, OAuth2 / OIDC enums, Schema.org classes). Since 2.0, this library no longer installs them : require them yourself if you use them.

## Why avoid magic strings ?

```php
// ❌ magic strings — no autocomplete, no typo detection, no rename safety
$http = new Client
(
    [
        'connect_timeout' => 5 ,
        'verify'          => true ,
        'timeout'         => 15 ,
        'headers'         => [ 'Authorization' => 'Bearer ' . $token ] ,
    ]
) ;

// ✅ typed constants — IDE autocomplete, refactor-safe, self-documenting
use GuzzleHttp\RequestOptions;
use oihana\m2m\enums\AuthScheme;
use oihana\m2m\enums\HttpHeader;

$http = new Client
(
    [
        RequestOptions::CONNECT_TIMEOUT => 5 ,
        RequestOptions::VERIFY          => true ,
        RequestOptions::TIMEOUT         => 15 ,
        RequestOptions::HEADERS         =>
        [
            HttpHeader::AUTHORIZATION => AuthScheme::prefix( AuthScheme::BEARER ) . $token ,
        ] ,
    ]
) ;
```

A typo in `'timeout'` is silently ignored by Guzzle, and the client then waits forever on a stalled server. A typo in `RequestOptions::TIMEOUT` is an error as soon as the line runs, and your IDE flags it before.

## The constants shipped with the library

| Concern                        | Constant                                       | Replaces                                                        |
|--------------------------------|------------------------------------------------|-----------------------------------------------------------------|
| HTTP header names              | `oihana\m2m\enums\HttpHeader::*`               | `'Accept'`, `'Authorization'`, `'Retry-After'`                  |
| HTTP methods                   | `oihana\m2m\enums\HttpMethod::*`               | `'GET'`, `'POST'`, `'PATCH'`, `'PUT'`, `'DELETE'`               |
| Auth scheme prefix             | `oihana\m2m\enums\AuthScheme::prefix(AuthScheme::BEARER)` | `'Bearer '`                                          |
| MIME type                      | `oihana\m2m\files\FileMimeType::JSON`          | `'application/json'`                                            |
| Keyfile field names            | `oihana\m2m\schema\Keyfile::*`                 | `'key'`, `'keyId'`, `'userId'`, `'clientId'`, `'issuer'`, `'apiBaseUrl'`, `'scope'`, `'audience'`, `'type'` |
| OAuth2 token request fields    | `oihana\m2m\schema\TokenRequestField::*`       | `'grant_type'`, `'scope'`, `'assertion'`                        |
| OAuth2 token request values    | `oihana\m2m\schema\TokenRequestValue::*`       | `'urn:ietf:params:oauth:grant-type:jwt-bearer'`, `'openid'`     |
| OAuth2 token response fields   | `oihana\m2m\schema\TokenResponseField::*`      | `'access_token'`, `'expires_in'`                                |
| JWT registered claim names     | `oihana\m2m\schema\JwtClaim::*`                | `'iss'`, `'sub'`, `'aud'`, `'iat'`, `'exp'`                     |
| JWT signing algorithm          | `oihana\m2m\schema\JWTAlgorithm::RS256`        | `'RS256'`                                                       |
| API error body fields          | `oihana\m2m\schema\ApiErrorField::*`           | `'reason'`, `'details'`, `'message'`                            |
| Retryable API statuses         | `oihana\m2m\exceptions\ApiResponseException::RETRYABLE_STATUSES` | `[ 429 , 502 , 503 , 504 ]`                   |
| Guzzle option keys             | `GuzzleHttp\RequestOptions::*` (Guzzle)        | `'http_errors'`, `'verify'`, `'timeout'`, `'headers'`, `'handler'`, `'proxy'`, … |

These classes hold only what the library itself uses. For anything else, either use the optional packages below or keep a raw string.

## Optional — a broader catalogue

When your own code needs more than the list above (other headers, status codes, OAuth2 / OIDC parameters), the oihana packages below provide it. **They are not installed by `oihana/php-m2m`** :

```shell
composer require oihana/php-enums oihana/php-files oihana/php-schema   # only the ones you use
```

| Concern                        | Constant (optional package)                               | Replaces                                                                         |
|--------------------------------|-----------------------------------------------------------|----------------------------------------------------------------------------------|
| Guzzle option keys             | `oihana\enums\http\GuzzleOption::*`                       | `'http_errors'`, `'verify'`, `'timeout'`, `'headers'`, `'handler'`, `'proxy'`, … |
| HTTP header names              | `oihana\enums\http\HttpHeader::*`                         | `'Authorization'`, `'Accept'`, `'Content-Type'`, `'User-Agent'`, `'X-Request-Id'`, … |
| HTTP methods                   | `oihana\enums\http\HttpMethod::*`                         | `'GET'`, `'POST'`, `'PATCH'`, `'PUT'`, `'DELETE'`, …                             |
| HTTP status codes              | `oihana\enums\http\HttpStatusCode::*` + helpers           | `200`, `401`, `500`, `429` magic numbers ; `getDescription()` / `getType()` / `fromException()` helpers |
| Auth scheme prefixes           | `oihana\enums\http\AuthScheme::prefix(AuthScheme::*)`     | `'Bearer '`, `'Basic '`, `'Digest '`, `'OAuth '`                                 |
| OAuth2 / OIDC request fields   | `oihana\enums\oauth2\OAuth2Parameter::*`                  | `'grant_type'`, `'scope'`, `'assertion'`, `'client_id'`, `'code_verifier'`, …    |
| OAuth2 / OIDC token response   | `oihana\enums\oauth2\OAuth2TokenField::*`                 | `'access_token'`, `'expires_in'`, `'refresh_token'`, `'id_token'`, …             |
| JWT registered claim names     | `xyz\oihana\schema\constants\JwtClaim::*`                 | `'iss'`, `'sub'`, `'aud'`, `'iat'`, `'exp'`, `'jti'`, `'nbf'`                    |
| JWT signing algorithms         | `xyz\oihana\schema\constants\JWTAlgorithm::*`             | `'RS256'`, `'HS256'`, `'PS512'`, … (+ `isSymmetric()` / `isAsymmetric()` helpers)|
| MIME types                     | `oihana\files\enums\FileMimeType::*`                      | `'application/json'`, `'text/html'`, `'application/xml'`, …                      |

Reference :
- [oihana/php-enums — GuzzleOption](https://github.com/BcommeBois/oihana-php-enums/blob/main/src/oihana/enums/http/GuzzleOption.php)
- [oihana/php-enums — HttpHeader](https://github.com/BcommeBois/oihana-php-enums/blob/main/src/oihana/enums/http/HttpHeader.php)
- [oihana/php-enums — HttpMethod](https://github.com/BcommeBois/oihana-php-enums/blob/main/src/oihana/enums/http/HttpMethod.php)
- [oihana/php-enums — HttpStatusCode](https://github.com/BcommeBois/oihana-php-enums/blob/main/src/oihana/enums/http/HttpStatusCode.php)
- [oihana/php-enums — AuthScheme](https://github.com/BcommeBois/oihana-php-enums/blob/main/src/oihana/enums/http/AuthScheme.php)
- [oihana/php-enums — OAuth2Parameter](https://github.com/BcommeBois/oihana-php-enums/blob/main/src/oihana/enums/oauth2/OAuth2Parameter.php)
- [oihana/php-enums — OAuth2TokenField](https://github.com/BcommeBois/oihana-php-enums/blob/main/src/oihana/enums/oauth2/OAuth2TokenField.php)
- [oihana/php-schema — JwtClaim](https://github.com/BcommeBois/oihana-php-schema/blob/main/src/xyz/oihana/schema/constants/JwtClaim.php)
- [oihana/php-schema — JWTAlgorithm](https://github.com/BcommeBois/oihana-php-schema/blob/main/src/xyz/oihana/schema/constants/JWTAlgorithm.php)
- [oihana/php-files — FileMimeType](https://github.com/BcommeBois/oihana-php-files/blob/main/src/oihana/files/enums/FileMimeType.php)

> **Note on overlap** — the library's own constants and the optional packages hold the same strings : `oihana\m2m\enums\HttpHeader::AUTHORIZATION` and `oihana\enums\http\HttpHeader::AUTHORIZATION` are both `'Authorization'`, `oihana\m2m\schema\TokenRequestField` covers a subset of `oihana\enums\oauth2\OAuth2Parameter`, `TokenResponseField` a subset of `OAuth2TokenField`. Mixing them is harmless ; within one file, pick one source and stick to it.

## Recipe 1 — typed Guzzle client

```php
use oihana\m2m\M2MApiClient;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;

$http = new Client
(
    [
        RequestOptions::CONNECT_TIMEOUT => 5 ,
        RequestOptions::VERIFY          => true ,
        RequestOptions::TIMEOUT         => 30 ,
        RequestOptions::PROXY           => 'http://corporate-proxy:8080' ,
        RequestOptions::HEADERS         =>
        [
            'User-Agent' => 'my-service/1.0 (+https://my-service.example.com)' , // or oihana\enums\http\HttpHeader::USER_AGENT (optional package)
        ] ,
    ]
) ;

$client = M2MApiClient::fromKeyfile
(
    keyfilePath : '/secrets/m2m-keyfile.json' ,
    http        : $http
) ;
```

No need to set `http_errors` : the client sends every request with `http_errors => false`, whatever the injected client says — see [advanced/http-client-injection.md](advanced/http-client-injection.md).

## Recipe 2 — typed subclass with custom headers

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
        ?Client $http     = null
    )
    {
        $this->tenantId  = $tenantId ;
        $this->transport = $http ?? new Client
        (
            [
                RequestOptions::CONNECT_TIMEOUT => self::DEFAULT_CONNECT_TIMEOUT ,
                RequestOptions::TIMEOUT         => self::DEFAULT_TIMEOUT ,
            ]
        ) ;

        parent::__construct( $keyfile , http : $this->transport ) ;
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
                'X-Request-Id'            => bin2hex( random_bytes( 8 ) ) ,  // or oihana\enums\http\HttpHeader::X_REQUEST_ID (optional package)
                'X-Tenant-Id'             => $this->tenantId ,                // application-specific header — no constant
            ] ,
            RequestOptions::HTTP_ERRORS => false ,                            // ⚠️ keep it : call() reads the status itself
        ] ;

        if( $body !== null )
        {
            $options[ RequestOptions::JSON ] = $body ;
        }

        return $this->transport->request( $method , $url , $options ) ;
    }
}
```

> `$url` is the absolute URL, already checked by `buildUrl()` : send it as is. The parent's Guzzle client is `private`, hence the `$transport` reference kept by the subclass — see [advanced/extending-the-client.md](advanced/extending-the-client.md#example-2--inject-a-tenant-header-on-every-call).

## Recipe 3 — typed retry middleware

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
        fn( int $retries ) :int => 1000 * ( 2 ** $retries )
    )
) ;

$http = new Client
(
    [
        RequestOptions::CONNECT_TIMEOUT => 5 ,
        RequestOptions::VERIFY          => true ,
        RequestOptions::TIMEOUT         => 15 ,
        RequestOptions::HANDLER         => $stack ,
    ]
) ;
```

`ApiResponseException::RETRYABLE_STATUSES` is the same list `isRetryable()` uses, so the middleware and your `catch` blocks agree on what is worth retrying.

## Recipe 4 — typed status-code inspection

Every answer that is not a `2xx` reaches your code as an `ApiResponseException`. Read its accessors instead of parsing the body or scattering magic numbers like `>= 500` or `=== 401` through your codebase :

```php
use oihana\m2m\exceptions\ApiResponseException;

try
{
    $widget = $client->get( '/widgets/42' ) ;
}
catch( ApiResponseException $e )
{
    if( $e->isRetryable() )
    {
        // 429 / 502 / 503 / 504 — wait, then try again.
        $delay = $e->getRetryAfter() ?? 5 ; // seconds, from the Retry-After header when the API sent one
        // … schedule a retry in $delay seconds
    }
    elseif( $e->getReason() === 'widget_archived' )
    {
        // A refusal your code knows how to handle, named by the API's `reason`.
    }
    else
    {
        error_log
        (
            sprintf
            (
                'API returned %d (%s): %s' ,
                $e->getStatusCode() ,
                $e->getReason()  ?? 'no reason' ,
                $e->getDetails() ?? substr( $e->getBody() , 0 , 400 )
            )
        ) ;
        throw $e ;
    }
}
```

`getReason()` and `getDetails()` are read from the `reason` and `details` (or `message`) members of a JSON error body ; they are `null` when the body is not JSON (an HTML error page from a proxy, for instance). `getBody()` always holds the raw body.

With the optional `oihana/php-enums` package, `oihana\enums\http\HttpStatusCode::getDescription( $e->getStatusCode() )` adds the standard description of the status (`'Not Found'`, …) to such a log line.

## Recipe 5 — a different assertion or grant

Changing the assertion (another algorithm, a `jti` claim) or the grant means overriding `getToken()`. The parent keeps its token cache, Guzzle client, keyfile, issuer, scope and token path `private`, and its 401 retry relies on that cache : read the constraints in [advanced/extending-the-client.md](advanced/extending-the-client.md#replacing-the-token-exchange) before writing one.

Such an override can reuse the library's constants for every wire name : `Keyfile::*` to read the keyfile, `JwtClaim::*` for the claims, `TokenRequestField::*` and `TokenRequestValue::GRANT_JWT_BEARER` for the form body, `TokenResponseField::*` to read the answer. `JWTAlgorithm` only holds `RS256` : for another algorithm, use the optional `xyz\oihana\schema\constants\JWTAlgorithm` or the raw string expected by `firebase/php-jwt`.

## Optional — typed Schema.org payloads with `oihana/php-schema`

> This section needs `composer require oihana/php-schema`. `oihana/php-m2m` neither installs nor uses it : the client takes the keyfile as a plain associative array.

`oihana/php-schema` exposes Schema.org-aligned typed classes for the auth domain. Its `Keyfile` schema (`xyz\oihana\schema\auth\Keyfile`) extends `org\schema\Thing` — meaning a keyfile can be handled as a JSON-LD-serialisable, IDE-typed object you can hydrate, validate, and emit without ever touching string keys.

```php
use xyz\oihana\schema\auth\Keyfile;

// Hydrate from JSON
$decoded = json_decode( file_get_contents( '/secrets/m2m-keyfile.json' ) , true ) ;
$keyfile = new Keyfile( $decoded ) ;

// Typed access — IDE autocomplete on every field
echo $keyfile->userId ;
echo $keyfile->apiBaseUrl ;
echo $keyfile->scope ;

// Pass to M2MApiClient (constructor accepts an associative array, so cast back)
use oihana\m2m\M2MApiClient;
$client = new M2MApiClient( (array) $keyfile ) ;

// Re-serialise as Schema.org-flavoured JSON-LD
echo json_encode( $keyfile , JSON_PRETTY_PRINT ) ;
// {
//   "@context": "https://schema.org",
//   "@type":    "Keyfile",
//   "userId":   "...",
//   ...
// }
```

> 🔒 A `Keyfile` object holds the private key in its public `key` property : unlike `M2MApiClient`, nothing in this library masks it, and `var_dump()`, `print_r()` or `json_encode()` of it can print it in clear. Keep it out of logs.

### Why this matters

- **IDE autocomplete + static analysis** — typos on `$keyfile->userId` are caught at parse time, unlike `$keyfile[ 'userId' ]`.
- **Schema.org compliance** — the JSON output carries `@context` and `@type`, ready to be consumed by any JSON-LD client (search engines, knowledge graphs, federation layers).
- **Validation hooks** — typed nullable properties make missing-field detection trivial (`if( $keyfile->userId === null )`).
- **Constants for keys** — when you only need the array form, `oihana\m2m\schema\Keyfile::USER_ID`, `Keyfile::API_BASE_URL`, … ship with this library, no extra package needed.

### Other auth schemas in `oihana/php-schema`

The same pattern applies to the rest of the auth domain — explore [`xyz\oihana\schema\auth\*`](https://github.com/BcommeBois/oihana-php-schema/tree/main/src/xyz/oihana/schema/auth) for typed classes covering OAuth2 tokens, OIDC discovery documents, JWKS, …

## When to NOT use the constants

- **Application-specific headers** (e.g. `X-Tenant-Id`, `X-Internal-Trace`) that are unique to your platform — keep them as raw strings (or define your own `MyAppHeader::` enum class).
- **Third-party API quirks** with non-standard header names — same logic.
- **Inline one-off scripts** where adding `use` statements adds more noise than the constants save.

For everything HTTP-standard, prefer the typed constants — your future self (and your IDE) will thank you.

## Going further

Optional packages, not installed by this library :

- [oihana/php-enums README](https://github.com/BcommeBois/oihana-php-enums) — the full catalogue of HTTP / OAuth / JWT / Schema.org / common enums.
- [oihana/php-schema README](https://github.com/BcommeBois/oihana-php-schema) — typed Schema.org-aligned data classes (Keyfile, OAuth2 tokens, JWKS, …) + JWT/OAuth constants.
- [oihana/php-files README](https://github.com/BcommeBois/oihana-php-files) — file system helpers and MIME types.
