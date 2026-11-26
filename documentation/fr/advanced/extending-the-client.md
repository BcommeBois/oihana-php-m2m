# Étendre le client

`M2MApiClient` expose un ensemble de méthodes `protected` comme **hooks d'extension** — héritez et surchargez-les pour ajouter de l'instrumentation par requête, des en-têtes personnalisés, la gestion d'enveloppes non-JSON ou les codes d'erreur d'une autre API, sans réécrire les méthodes publiques des verbes.

> 💡 Les exemples ci-dessous utilisent les constantes typées livrées avec la bibliothèque (`oihana\m2m\enums\*`, `oihana\m2m\files\FileMimeType`) et les `GuzzleHttp\RequestOptions` de Guzzle lui-même plutôt que des magic strings — voir [Astuces & bonnes pratiques](../tips.md) pour le rationnel et le catalogue complet des constantes.

## Hooks d'extension

| Méthode                                                                                                 | Rôle                                                                                                 |
|---------------------------------------------------------------------------------------------------------|------------------------------------------------------------------------------------------------------|
| `buildCacheKey() :string`                                                                               | Construit la clé du token dans le cache partagé. À surcharger pour ajouter un préfixe propre à votre application. |
| `buildUrl( string $path ) :string`                                                                      | Construit l'URL absolue d'un chemin et vérifie qu'elle reste sur l'hôte de l'API. À surcharger seulement pour durcir la vérification ; appelez toujours `parent::buildUrl()`. |
| `call( string $method , string $path , ?array $body = null ) :array`                                    | Le cycle complet d'une requête : URL, token, retry sur 401, traduction des erreurs, décodage.        |
| `doRequest( string $method , string $url , ?array $body , string $token ) :ResponseInterface`           | Envoie une requête avec le Bearer. Injecter des en-têtes (tenant, corrélation, observabilité), chronométrer l'appel. |
| `decodeResponse( ResponseInterface $response ) :array`                                                  | Décode le corps d'une réponse **2xx**. Supporter des payloads non-JSON, imposer une enveloppe typée, … |
| `isFinalUnauthorized( ?string $reason ) :bool`                                                          | Dit si un `401` portant ce `reason` ne doit PAS être réessayé. Par défaut : `FINAL_UNAUTHORIZED_REASONS`. |
| `onCacheFailure( Throwable $error ) :void`                                                              | Reçoit chaque erreur du cache partagé, que le client avale. Vide par défaut : à surcharger pour journaliser. |
| `readRetryAfter( ResponseInterface $response ) :?int`                                                   | Lit l'en-tête `Retry-After` (secondes ou date HTTP) d'une réponse.                                   |
| `toApiResponseException( ResponseInterface $response ) :ApiResponseException`                           | Construit l'exception d'une réponse non-2xx, en lisant `reason` et `details` (ou `message`) dans son corps JSON. |

`ResponseInterface` est `Psr\Http\Message\ResponseInterface`. Deux points à garder en tête :

- `doRequest()` reçoit l'**URL absolue**, déjà vérifiée par `buildUrl()` — envoyez-la telle quelle, ne la reconstruisez jamais à partir du chemin.
- `decodeResponse()` ne voit que des réponses `2xx` : quand il s'exécute, `call()` a déjà transformé tout autre statut en `ApiResponseException` (ou en `KeyfileInvalidException` après deux `401`).

Tous les hooks sont documentés en PHPDoc sur la classe elle-même. Appelez toujours `parent::xxx()` sauf si vous voulez intentionnellement contourner le comportement parent.

## Exemple 1 — timing de requête + IDs de corrélation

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

Ne journalisez jamais `$token` : c'est le token d'accès. `doRequest()` n'est appelé que pour les appels à l'API, pas pour l'échange de token — journalisez l'échange avec un middleware Guzzle (voir [http-client-injection.md](http-client-injection.md)).

## Exemple 2 — injecter un en-tête tenant sur chaque appel

Le client Guzzle du parent est `private`. Pour envoyer la requête vous-même, gardez votre propre référence au client et passez la même au parent :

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
                'X-Tenant-Id'             => $this->tenantId ,    // en-tête spécifique à l'application — pas de constante
            ] ,
            RequestOptions::HTTP_ERRORS => false ,                // ⚠️ à garder : call() lit le statut lui-même
        ] ;

        if( $body !== null )
        {
            $options[ RequestOptions::JSON ] = $body ;
        }

        return $this->transport->request( $method , $url , $options ) ;
    }
}
```

> **Note sur `http_errors`** : le `doRequest()` du parent envoie chaque requête avec `http_errors => false`. Une surcharge qui envoie la requête elle-même doit faire de même — sinon Guzzle lève sur le `401` avant que `call()` ne puisse le réessayer, et sur toute autre erreur avant que `call()` ne puisse la transformer en `ApiResponseException`.

> **Alternative sans héritage** : un en-tête statique peut aussi être ajouté par un `Middleware::mapRequest()` Guzzle poussé sur la handler stack du client injecté — voir [http-client-injection.md](http-client-injection.md). Il s'applique alors aussi à l'échange de token.

## Exemple 3 — déballer une enveloppe typée

Supposons que l'API enveloppe chaque réponse réussie dans `{ "result": { … } }`. Surchargez `decodeResponse()` pour retourner l'objet intérieur et refuser un `2xx` qui ne suit pas l'enveloppe :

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

Inutile d'inspecter le statut pour les erreurs ici : `decodeResponse()` ne s'exécute que sur des réponses `2xx`, le surcharger n'interfère donc jamais avec le retry sur 401 ni avec `ApiResponseException`.

## Exemple 4 — contourner ou amender la politique de retry sur 401

Pour un endpoint où vous préférez voir le 401 remonter brut (par ex. un health check explicite `/auth/whoami`), déclarez tout `401` final :

```php
use oihana\m2m\M2MApiClient;

class NoRetryM2MClient extends M2MApiClient
{
    protected function isFinalUnauthorized( ?string $reason ) :bool
    {
        return true ; // tout 401 est levé aussitôt en ApiResponseException, sans nouvel échange
    }
}
```

Pour garder le retry mais reconnaître les codes d'une autre API, ajoutez-les à la liste par défaut :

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

Préférez ce hook à une surcharge de `call()` : une surcharge de `call()` doit toujours passer par `buildUrl()`, et toujours transformer chaque réponse non-2xx en exception via `toApiResponseException()`, sans quoi elle perdrait les garanties du parent.

## Exemple 5 — lire le corps d'erreur d'une autre API

Le `toApiResponseException()` par défaut lit `reason` et `details` (ou `message`) à la racine d'un corps d'erreur JSON. Pour une API qui répond `{ "error": { "code": "…", "message": "…" } }` :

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

Le `reason` construit ici est aussi celui que reçoit `isFinalUnauthorized()` pour un `401`.

## Exemple 6 — journaliser les pannes du cache partagé

Un cache partagé en panne ne fait jamais échouer un appel : le client avale l'erreur et fait un échange à la place. Pour que ce ne reste pas muet, journalisez ce que reçoit `onCacheFailure()` :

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

## Remplacer l'échange de token

`getToken()` est public et peut être surchargé — pour un autre algorithme de signature, des claims supplémentaires, ou un autre grant. Trois contraintes avant de s'y lancer :

- **L'état du parent est privé** : le cache de token, le client Guzzle, le keyfile, l'issuer, le scope et le chemin du token endpoint. Votre sous-classe garde ses propres copies, depuis ses arguments de constructeur, et son propre cache.
- **Le cache partagé appartient au `getToken()` du parent.** Une surcharge qui n'appelle pas `parent::getToken()` ne le lit ni ne l'écrit.
- **Le retry sur 401 s'appuie sur le cache.** Sur un `401`, `call()` vide le cache du parent, puis rappelle `getToken()`. Une sous-classe qui a son propre cache doit le vider aussi, sinon elle rend le token périmé et le rejeu finit en `KeyfileInvalidException`. L'endroit le plus simple est `doRequest()` :

  ```php
  protected function doRequest( string $method , string $url , ?array $body , #[\SensitiveParameter] string $token ) :ResponseInterface
  {
      $response = parent::doRequest( $method , $url , $body , $token ) ;

      if( $response->getStatusCode() === 401 )
      {
          $this->forgetToken() ; // votre propre cache
      }

      return $response ;
  }
  ```

- **Gardez le sens des exceptions**, pour que les blocs `catch` des appelants fonctionnent toujours : `KeyfileInvalidException` quand l'IdP refuse l'assertion, `IdentityProviderUnavailableException` quand il ne peut pas répondre. Envoyez l'échange avec `allow_redirects => false` et `http_errors => false`, comme le parent.

Les constantes de `oihana\m2m\schema` (`Keyfile`, `JwtClaim`, `JWTAlgorithm`, `TokenRequestField`, `TokenRequestValue`, `TokenResponseField`) couvrent les noms de champs dont une telle surcharge a besoin.

## Quand NE PAS hériter

Pour la plupart des cas d'usage, préférez :

- **Les middlewares Guzzle** pour les préoccupations HTTP transversales (logs, retry-on-5xx, télémétrie) — voir [http-client-injection.md](http-client-injection.md).
- **Les surcharges constructeur** pour les ajustements par environnement (`apiBaseUrl` différent, `tokenPath` différent, `scope` différent).

N'héritez que si vous avez besoin d'un comportement qui dépend du cycle de vie de `M2MApiClient` (cache de token, politique de retry, décodage de réponse, traduction des erreurs) — c'est-à-dire un comportement que des middlewares HTTP purs ne peuvent pas exprimer.
