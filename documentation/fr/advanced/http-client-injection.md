# Injection de client HTTP

`M2MApiClient` accepte un `Client` Guzzle pré-configuré via l'argument constructeur `$http`. C'est la façon la plus propre d'injecter des **préoccupations HTTP transversales** sans hériter — logs, retry-on-5xx, télémétrie, paramètres TLS personnalisés, configuration proxy, …

> 💡 Les exemples ci-dessous utilisent les constantes `GuzzleHttp\RequestOptions` de Guzzle lui-même pour les clés d'options, et les constantes livrées avec la bibliothèque (`oihana\m2m\enums\*`, `oihana\m2m\exceptions\*`) — aucun paquet supplémentaire. Voir [Astuces & bonnes pratiques](../tips.md) pour le catalogue complet.

## Client Guzzle par défaut

Quand `$http` est omis, le constructeur construit un client Guzzle par défaut :

```php
use GuzzleHttp\RequestOptions;
use oihana\m2m\M2MApiClient;

new \GuzzleHttp\Client
(
    [
        RequestOptions::CONNECT_TIMEOUT => M2MApiClient::DEFAULT_CONNECT_TIMEOUT , // 5 secondes pour ouvrir la connexion
        RequestOptions::TIMEOUT         => M2MApiClient::DEFAULT_TIMEOUT ,         // 15 secondes pour la requête entière
        RequestOptions::VERIFY          => true ,                                  // vérifier les certificats TLS
    ]
) ;
```

Ces défauts sont intentionnels :

- **`connect_timeout => 5`** et **`timeout => 15`** empêchent les blocages indéfinis. Ajustez-les sur votre propre client selon la latence pire-cas de votre API.
- **`verify => true`** correspond au défaut Guzzle ; mentionné ici pour rendre explicite la posture de sécurité.

## Ce que le client pose sur chaque requête

Quel que soit le client injecté, `M2MApiClient` pose quelques options **par requête**, qui l'emportent sur les défauts du client :

- **`http_errors => false`** sur l'échange de token et sur chaque appel à l'API — le client lit le statut lui-même (retry sur 401, `ApiResponseException`, `KeyfileInvalidException`, …). Un client construit avec `http_errors => true` fonctionne donc tel quel : vous n'avez plus à le désactiver vous-même.
- **`allow_redirects => false`** sur l'échange de token — l'assertion signée ne quitte jamais l'hôte du fournisseur d'identité. Une redirection répondue par l'IdP lève une `IdentityProviderUnavailableException`.
- Les en-têtes **`Authorization: Bearer …`** et **`Accept: application/json`** sur chaque appel à l'API, plus le corps JSON quand le verbe en porte un.

Les autres options de votre client (timeouts, proxy, handler stack, en-têtes par défaut, `allow_redirects` sur les appels à l'API, …) s'appliquent telles que configurées.

## Injecter un client Guzzle personnalisé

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

> Un client injecté remplace entièrement celui par défaut : posez-y vous-même `connect_timeout` et `timeout`, les défauts de Guzzle attendent indéfiniment.

## Ajouter un middleware de logging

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

Chaque échange de token et chaque appel API arrive désormais dans `/var/log/m2m.log`.

> 🔒 Tenez le format à l'écart de `{request}`, `{req_body}` et `{req_headers}` : le corps de l'échange de token contient l'assertion signée, et chaque appel API porte le token d'accès dans son en-tête `Authorization`.

## Ajouter un middleware de retry-on-5xx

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

Les `429`, `502`, `503`, `504` et les erreurs de connexion sont désormais réessayés avec backoff exponentiel, avant que `M2MApiClient` ne voie la réponse. La politique de retry sur 401 de `M2MApiClient` se superpose — préoccupation différente, budget de retry différent. Quand le middleware abandonne, la dernière réponse remonte comme d'habitude : une `ApiResponseException` pour l'API, une `IdentityProviderUnavailableException` pour le token endpoint.

> Le middleware réessaie tous les verbes, `POST` compris. Si votre API ne rend pas `POST` idempotent, filtrez sur `$request->getMethod()`.

## Ajouter de l'instrumentation OpenTelemetry

Pour des traces bout-en-bout, poussez le middleware Guzzle OpenTelemetry (ou n'importe quel équivalent pour votre bibliothèque de tracing) sur la stack — chaque requête M2M propagera alors le contexte de trace actif et émettra un span.

Le câblage exact dépend de la configuration de votre SDK OpenTelemetry, mais le pattern est le même que pour les middlewares logging / retry ci-dessus : construire la handler stack, pousser le middleware, passer `[ RequestOptions::HANDLER => $stack ]` au constructeur Guzzle, injecter le client dans `M2MApiClient`.

## Tester avec un mock handler

Le même point d'injection sert aux tests unitaires : un `MockHandler` Guzzle répond à l'échange de token et aux appels API sans aucun réseau. C'est ainsi que la suite de la bibliothèque couvre le chemin de l'échange de token.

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
    keyfile : $keyfile , // un keyfile de test, sa clé générée par le test
    http    : new Client( [ RequestOptions::HANDLER => HandlerStack::create( $mock ) ] )
) ;

$widget = $client->get( '/widgets/42' ) ;
```

La clé privée doit tout de même être une vraie clé RSA — l'assertion est signée avant que le mock ne réponde. Générez-en une jetable dans le test (`openssl_pkey_new()`), n'en committez jamais.

## Pourquoi injecter vs hériter ?

| Préoccupation                          | Injecter middleware Guzzle | Hériter de `M2MApiClient` |
|----------------------------------------|----------------------------|---------------------------|
| Logs, télémétrie, retry-on-5xx         | ✅                          | ❌ (overkill)              |
| Config TLS, proxy, user-agent          | ✅                          | ❌ (overkill)              |
| ID de corrélation par appel            | ✅ (via middleware)         | ✅ (via `doRequest`)       |
| En-tête tenant / multi-tenant          | Les deux fonctionnent      | ✅ (plus propre si stateful)|
| Contourner / amender la politique de retry sur 401 | ❌ (préoccupation HTTP-only) | ✅ (`isFinalUnauthorized`) |
| Reconnaître les codes d'erreur d'une autre API | ❌                  | ✅ (`toApiResponseException`) |
| Cache de token custom (par ex. Redis)  | ❌                          | ✅ (avec précaution — voir [extending-the-client.md](extending-the-client.md#remplacer-léchange-de-token)) |

Règle de pouce : si la préoccupation reste à la couche HTTP, injectez un middleware. Si elle touche au cycle de vie de M2MApiClient, héritez.
