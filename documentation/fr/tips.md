# Astuces & bonnes pratiques

`oihana/php-m2m` livre les **constantes typées** dont il a besoin pour chaque magic string HTTP / OAuth2 / JWT / MIME qu'il utilise — sans paquet supplémentaire. Guzzle fournit lui-même les clés d'options, dans `GuzzleHttp\RequestOptions`.

Utilisez-les dans vos sous-classes, vos configurations Guzzle personnalisées et vos middlewares pour garder votre code auto-documenté, sûr en typage et résistant au refactoring.

[`oihana/php-enums`](https://github.com/BcommeBois/oihana-php-enums), [`oihana/php-files`](https://github.com/BcommeBois/oihana-php-files) et [`oihana/php-schema`](https://github.com/BcommeBois/oihana-php-schema) restent disponibles en paquets **optionnels**, pour un catalogue plus large (tous les en-têtes HTTP, tous les codes de statut, enums OAuth2 / OIDC, classes Schema.org). Depuis la 2.0, cette bibliothèque ne les installe plus : requérez-les vous-même si vous les utilisez.

## Pourquoi éviter les magic strings ?

```php
// ❌ magic strings — pas d'autocomplétion, pas de détection de typo, pas de sécurité au renommage
$http = new Client
(
    [
        'connect_timeout' => 5 ,
        'verify'          => true ,
        'timeout'         => 15 ,
        'headers'         => [ 'Authorization' => 'Bearer ' . $token ] ,
    ]
) ;

// ✅ constantes typées — autocomplétion IDE, sûr au refactoring, auto-documenté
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

Une typo dans `'timeout'` est ignorée en silence par Guzzle, et le client attend alors indéfiniment un serveur bloqué. Une typo dans `RequestOptions::TIMEOUT` est une erreur dès que la ligne s'exécute, et votre IDE la signale avant.

## Les constantes livrées avec la bibliothèque

| Préoccupation                  | Constante                                      | Remplace                                                        |
|--------------------------------|------------------------------------------------|-----------------------------------------------------------------|
| Noms d'en-têtes HTTP           | `oihana\m2m\enums\HttpHeader::*`               | `'Accept'`, `'Authorization'`, `'Retry-After'`                  |
| Méthodes HTTP                  | `oihana\m2m\enums\HttpMethod::*`               | `'GET'`, `'POST'`, `'PATCH'`, `'PUT'`, `'DELETE'`               |
| Préfixe de schéma d'auth       | `oihana\m2m\enums\AuthScheme::prefix(AuthScheme::BEARER)` | `'Bearer '`                                          |
| Type MIME                      | `oihana\m2m\files\FileMimeType::JSON`          | `'application/json'`                                            |
| Noms des champs du keyfile     | `oihana\m2m\schema\Keyfile::*`                 | `'key'`, `'keyId'`, `'userId'`, `'clientId'`, `'issuer'`, `'apiBaseUrl'`, `'scope'`, `'audience'`, `'type'` |
| Champs de requête de token OAuth2 | `oihana\m2m\schema\TokenRequestField::*`    | `'grant_type'`, `'scope'`, `'assertion'`                        |
| Valeurs de requête de token OAuth2 | `oihana\m2m\schema\TokenRequestValue::*`   | `'urn:ietf:params:oauth:grant-type:jwt-bearer'`, `'openid'`     |
| Champs de réponse de token OAuth2 | `oihana\m2m\schema\TokenResponseField::*`   | `'access_token'`, `'expires_in'`                                |
| Noms de claims JWT enregistrés | `oihana\m2m\schema\JwtClaim::*`                | `'iss'`, `'sub'`, `'aud'`, `'iat'`, `'exp'`                     |
| Algorithme de signature JWT    | `oihana\m2m\schema\JWTAlgorithm::RS256`        | `'RS256'`                                                       |
| Champs du corps d'erreur de l'API | `oihana\m2m\schema\ApiErrorField::*`        | `'reason'`, `'details'`, `'message'`                            |
| Statuts d'API à réessayer      | `oihana\m2m\exceptions\ApiResponseException::RETRYABLE_STATUSES` | `[ 429 , 502 , 503 , 504 ]`                   |
| Clés d'options Guzzle          | `GuzzleHttp\RequestOptions::*` (Guzzle)        | `'http_errors'`, `'verify'`, `'timeout'`, `'headers'`, `'handler'`, `'proxy'`, … |

Ces classes ne contiennent que ce que la bibliothèque utilise elle-même. Pour le reste, utilisez les paquets optionnels ci-dessous ou gardez une chaîne brute.

## Optionnel — un catalogue plus large

Quand votre propre code a besoin de plus que la liste ci-dessus (autres en-têtes, codes de statut, paramètres OAuth2 / OIDC), les paquets oihana ci-dessous le fournissent. **Ils ne sont pas installés par `oihana/php-m2m`** :

```shell
composer require oihana/php-enums oihana/php-files oihana/php-schema   # seulement ceux que vous utilisez
```

| Préoccupation                  | Constante (paquet optionnel)                              | Remplace                                                                         |
|--------------------------------|-----------------------------------------------------------|----------------------------------------------------------------------------------|
| Clés d'options Guzzle          | `oihana\enums\http\GuzzleOption::*`                       | `'http_errors'`, `'verify'`, `'timeout'`, `'headers'`, `'handler'`, `'proxy'`, … |
| Noms d'en-têtes HTTP           | `oihana\enums\http\HttpHeader::*`                         | `'Authorization'`, `'Accept'`, `'Content-Type'`, `'User-Agent'`, `'X-Request-Id'`, … |
| Méthodes HTTP                  | `oihana\enums\http\HttpMethod::*`                         | `'GET'`, `'POST'`, `'PATCH'`, `'PUT'`, `'DELETE'`, …                             |
| Codes de statut HTTP           | `oihana\enums\http\HttpStatusCode::*` + helpers           | nombres magiques `200`, `401`, `500`, `429` ; helpers `getDescription()` / `getType()` / `fromException()` |
| Préfixes de schéma d'auth      | `oihana\enums\http\AuthScheme::prefix(AuthScheme::*)`     | `'Bearer '`, `'Basic '`, `'Digest '`, `'OAuth '`                                 |
| Champs de requête OAuth2 / OIDC | `oihana\enums\oauth2\OAuth2Parameter::*`                 | `'grant_type'`, `'scope'`, `'assertion'`, `'client_id'`, `'code_verifier'`, …    |
| Réponse de token OAuth2 / OIDC | `oihana\enums\oauth2\OAuth2TokenField::*`                 | `'access_token'`, `'expires_in'`, `'refresh_token'`, `'id_token'`, …             |
| Noms de claims JWT enregistrés | `xyz\oihana\schema\constants\JwtClaim::*`                 | `'iss'`, `'sub'`, `'aud'`, `'iat'`, `'exp'`, `'jti'`, `'nbf'`                    |
| Algorithmes de signature JWT   | `xyz\oihana\schema\constants\JWTAlgorithm::*`             | `'RS256'`, `'HS256'`, `'PS512'`, … (+ helpers `isSymmetric()` / `isAsymmetric()`)|
| Types MIME                     | `oihana\files\enums\FileMimeType::*`                      | `'application/json'`, `'text/html'`, `'application/xml'`, …                      |

Référence :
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

> **Note sur le recouvrement** — les constantes de la bibliothèque et celles des paquets optionnels portent les mêmes chaînes : `oihana\m2m\enums\HttpHeader::AUTHORIZATION` et `oihana\enums\http\HttpHeader::AUTHORIZATION` valent toutes deux `'Authorization'`, `oihana\m2m\schema\TokenRequestField` couvre une partie de `oihana\enums\oauth2\OAuth2Parameter`, `TokenResponseField` une partie de `OAuth2TokenField`. Les mélanger est sans danger ; dans un même fichier, choisissez une source et tenez-vous-y.

## Recette 1 — client Guzzle typé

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
            'User-Agent' => 'my-service/1.0 (+https://my-service.example.com)' , // ou oihana\enums\http\HttpHeader::USER_AGENT (paquet optionnel)
        ] ,
    ]
) ;

$client = M2MApiClient::fromKeyfile
(
    keyfilePath : '/secrets/m2m-keyfile.json' ,
    http        : $http
) ;
```

Inutile de poser `http_errors` : le client envoie chaque requête avec `http_errors => false`, quoi que dise le client injecté — voir [advanced/http-client-injection.md](advanced/http-client-injection.md).

## Recette 2 — sous-classe typée avec en-têtes personnalisés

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
                'X-Request-Id'            => bin2hex( random_bytes( 8 ) ) ,  // ou oihana\enums\http\HttpHeader::X_REQUEST_ID (paquet optionnel)
                'X-Tenant-Id'             => $this->tenantId ,                // en-tête spécifique à l'application — pas de constante
            ] ,
            RequestOptions::HTTP_ERRORS => false ,                            // ⚠️ à garder : call() lit le statut lui-même
        ] ;

        if( $body !== null )
        {
            $options[ RequestOptions::JSON ] = $body ;
        }

        return $this->transport->request( $method , $url , $options ) ;
    }
}
```

> `$url` est l'URL absolue, déjà vérifiée par `buildUrl()` : envoyez-la telle quelle. Le client Guzzle du parent est `private`, d'où la référence `$transport` gardée par la sous-classe — voir [advanced/extending-the-client.md](advanced/extending-the-client.md#exemple-2--injecter-un-en-tête-tenant-sur-chaque-appel).

## Recette 3 — middleware retry typé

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

`ApiResponseException::RETRYABLE_STATUSES` est la liste qu'utilise `isRetryable()` : le middleware et vos blocs `catch` s'accordent sur ce qui vaut la peine d'être réessayé.

## Recette 4 — inspection typée du code de statut

Toute réponse qui n'est pas un `2xx` arrive dans votre code sous forme d'`ApiResponseException`. Lisez ses accesseurs plutôt que de parser le corps ou de disperser des nombres magiques comme `>= 500` ou `=== 401` dans votre code :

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
        // 429 / 502 / 503 / 504 — attendre, puis réessayer.
        $delay = $e->getRetryAfter() ?? 5 ; // secondes, depuis l'en-tête Retry-After quand l'API en a envoyé un
        // … planifier un nouvel essai dans $delay secondes
    }
    elseif( $e->getReason() === 'widget_archived' )
    {
        // Un refus que votre code sait traiter, nommé par le `reason` de l'API.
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

`getReason()` et `getDetails()` sont lus dans les membres `reason` et `details` (ou `message`) d'un corps d'erreur JSON ; ils valent `null` quand le corps n'est pas du JSON (une page d'erreur HTML d'un proxy, par exemple). `getBody()` contient toujours le corps brut.

Avec le paquet optionnel `oihana/php-enums`, `oihana\enums\http\HttpStatusCode::getDescription( $e->getStatusCode() )` ajoute la description standard du statut (`'Not Found'`, …) à une telle ligne de log.

## Recette 5 — une autre assertion ou un autre grant

Changer l'assertion (un autre algorithme, un claim `jti`) ou le grant oblige à surcharger `getToken()`. Le parent garde `private` son cache de token, son client Guzzle, le keyfile, l'issuer, le scope et le chemin du token endpoint, et son retry sur 401 s'appuie sur ce cache : lisez les contraintes de [advanced/extending-the-client.md](advanced/extending-the-client.md#remplacer-léchange-de-token) avant d'en écrire une.

Une telle surcharge peut réutiliser les constantes de la bibliothèque pour chaque nom du protocole : `Keyfile::*` pour lire le keyfile, `JwtClaim::*` pour les claims, `TokenRequestField::*` et `TokenRequestValue::GRANT_JWT_BEARER` pour le corps du formulaire, `TokenResponseField::*` pour lire la réponse. `JWTAlgorithm` ne contient que `RS256` : pour un autre algorithme, utilisez le `xyz\oihana\schema\constants\JWTAlgorithm` optionnel ou la chaîne brute attendue par `firebase/php-jwt`.

## Optionnel — payloads typés Schema.org avec `oihana/php-schema`

> Cette section demande `composer require oihana/php-schema`. `oihana/php-m2m` ne l'installe ni ne l'utilise : le client prend le keyfile en simple tableau associatif.

`oihana/php-schema` expose des classes typées alignées Schema.org pour le domaine auth. Son schéma `Keyfile` (`xyz\oihana\schema\auth\Keyfile`) hérite de `org\schema\Thing` — ce qui veut dire qu'un keyfile peut être manipulé comme un objet JSON-LD-sérialisable, typé pour l'IDE, que vous pouvez hydrater, valider et émettre sans jamais toucher aux clés en chaîne.

```php
use xyz\oihana\schema\auth\Keyfile;

// Hydratation depuis JSON
$decoded = json_decode( file_get_contents( '/secrets/m2m-keyfile.json' ) , true ) ;
$keyfile = new Keyfile( $decoded ) ;

// Accès typé — autocomplétion IDE sur chaque champ
echo $keyfile->userId ;
echo $keyfile->apiBaseUrl ;
echo $keyfile->scope ;

// Passage à M2MApiClient (le constructeur accepte un tableau associatif, donc cast en arrière)
use oihana\m2m\M2MApiClient;
$client = new M2MApiClient( (array) $keyfile ) ;

// Re-sérialisation en JSON-LD façon Schema.org
echo json_encode( $keyfile , JSON_PRETTY_PRINT ) ;
// {
//   "@context": "https://schema.org",
//   "@type":    "Keyfile",
//   "userId":   "...",
//   ...
// }
```

> 🔒 Un objet `Keyfile` porte la clé privée dans sa propriété publique `key` : contrairement à `M2MApiClient`, rien dans cette bibliothèque ne la masque, et `var_dump()`, `print_r()` ou `json_encode()` de l'objet peuvent l'afficher en clair. Gardez-le hors des logs.

### Pourquoi ça compte

- **Autocomplétion IDE + analyse statique** — les typos sur `$keyfile->userId` sont attrapées au parse, contrairement à `$keyfile[ 'userId' ]`.
- **Conformité Schema.org** — le JSON de sortie porte `@context` et `@type`, prêt à être consommé par n'importe quel client JSON-LD (moteurs de recherche, knowledge graphs, couches de fédération).
- **Hooks de validation** — les propriétés typées nullable rendent triviale la détection de champ manquant (`if( $keyfile->userId === null )`).
- **Constantes pour les clés** — quand seule la forme tableau vous sert, `oihana\m2m\schema\Keyfile::USER_ID`, `Keyfile::API_BASE_URL`, … sont livrées avec cette bibliothèque, sans paquet supplémentaire.

### Autres schémas auth dans `oihana/php-schema`

Le même pattern s'applique au reste du domaine auth — explorez [`xyz\oihana\schema\auth\*`](https://github.com/BcommeBois/oihana-php-schema/tree/main/src/xyz/oihana/schema/auth) pour des classes typées couvrant les tokens OAuth2, les documents OIDC discovery, JWKS, …

## Quand NE PAS utiliser les constantes

- **En-têtes spécifiques à l'application** (par ex. `X-Tenant-Id`, `X-Internal-Trace`) qui sont propres à votre plateforme — gardez-les en chaînes brutes (ou définissez votre propre classe enum `MyAppHeader::`).
- **Bizarreries d'API tierces** avec des noms d'en-têtes non-standards — même logique.
- **Scripts inline ponctuels** où ajouter des `use` produit plus de bruit que les constantes n'apportent de valeur.

Pour tout ce qui est HTTP-standard, préférez les constantes typées — votre futur vous (et votre IDE) vous remercieront.

## Pour aller plus loin

Paquets optionnels, non installés par cette bibliothèque :

- [README oihana/php-enums](https://github.com/BcommeBois/oihana-php-enums) — le catalogue complet des enums HTTP / OAuth / JWT / Schema.org / communs.
- [README oihana/php-schema](https://github.com/BcommeBois/oihana-php-schema) — classes de données typées alignées Schema.org (Keyfile, tokens OAuth2, JWKS, …) + constantes JWT/OAuth.
- [README oihana/php-files](https://github.com/BcommeBois/oihana-php-files) — helpers système de fichiers et types MIME.
