# Passer de la 1.x à la 2.0

> **De la 2.0 à la 2.1 : rien à faire.** La 2.1 ajoute un cache partagé facultatif du token d'accès (l'argument
> `cache` du constructeur et de `fromKeyfile()`), pour les applications web qui construisent un client à chaque
> requête. Sans lui, le client se comporte exactement comme en 2.0. Voir [token-lifecycle.md](token-lifecycle.md#partager-le-token-entre-processus).

La 2.0 change la façon dont les échecs sont signalés, et allège les dépendances. La plupart des appelants n'ont qu'à
revoir leurs blocs `catch`.

## 1. Installation

```shell
composer require oihana/php-m2m:^2.0
```

La bibliothèque ne dépend plus de `oihana/php-enums`, `oihana/php-files` ni `oihana/php-schema` : elle s'installe dans
un projet en `minimum-stability: stable`, et n'a besoin que de `ext-json`, `ext-openssl`, `firebase/php-jwt` (`^6.10`
ou `^7.0`) et `guzzlehttp/guzzle` (`^7.8` ou `^8.0`).

Si votre code importait des constantes de ces paquets **à travers** cette bibliothèque (par exemple
`xyz\oihana\schema\auth\Keyfile`), installez-les vous-même, ou utilisez les constantes de la bibliothèque :
`oihana\m2m\schema\Keyfile`, `oihana\m2m\schema\JwtClaim`, `oihana\m2m\enums\HttpHeader`, …

## 2. Un code autre que `2xx` lève désormais une exception

| 1.x | 2.0 |
|---|---|
| Un `403`, `404`, `500` ou `503` revenait comme le corps décodé — souvent `[]` — sans son code. | `ApiResponseException`, avec `getStatusCode()`, `getReason()`, `getDetails()`, `getRetryAfter()`, `isRetryable()`. |
| Une page d'erreur HTML revenait comme `[]`. | `ApiResponseException`, la page dans `getBody()`. |

Si votre code testait le tableau rendu pour y chercher une erreur, attrapez plutôt `ApiResponseException` :

```php
// 1.x
$response = $client->get( '/widgets/42' ) ;
if( $response === [] ) { /* erreur ou vide ? */ }

// 2.0
try
{
    $widget = $client->get( '/widgets/42' ) ;
}
catch( ApiResponseException $e )
{
    if( $e->getStatusCode() === 404 ) { /* introuvable */ }
}
```

## 3. Une panne du fournisseur d'identité n'est plus un keyfile invalide

| Cause | 1.x | 2.0 |
|---|---|---|
| Le fournisseur d'identité refuse l'assertion (`4xx`) | `KeyfileInvalidException` | `KeyfileInvalidException` |
| Le fournisseur d'identité est injoignable, répond `5xx`, `429`, une redirection, ou pas de jeton | `KeyfileInvalidException` | `IdentityProviderUnavailableException` |
| La clé privée ne peut pas signer | `DomainException` de la couche JWT | `KeyfileInvalidException` |

Les trois héritent de `M2MException` : attrapez-la pour garder un seul gestionnaire.

## 4. Certains `401` ne sont plus réessayés

Un `401` dont la `reason` dit que l'identité elle-même est refusée (`service_inactive`, `service_expired`,
`account_disabled`) lève désormais `ApiResponseException` tout de suite, au lieu d'un échange inutile suivi de
`KeyfileInvalidException`.

## 5. Un transport plus strict

- `issuer` et `apiBaseUrl` doivent être en `https://`. Pour un essai local contre `http://localhost`, passez
  `allowInsecure : true` — jamais en production.
- Un chemin de requête doit commencer par une seule `/` : `get( 'widgets' )` ou `get( '//hote/x' )` lèvent désormais
  `InvalidArgumentException`.
- Le point d'échange du jeton ne suit aucune redirection.

## 6. Sous-classes

| Point d'extension | 1.x | 2.0 |
|---|---|---|
| `doRequest()` | `( string $method , string $path , ?array $body , string $token ) : GuzzleHttp\Psr7\Response` | `( string $method , string $url , ?array $body , string $token ) : Psr\Http\Message\ResponseInterface` — reçoit l'URL absolue, déjà vérifiée |
| `decodeResponse()` | appelée pour tous les codes | appelée pour les `2xx` seulement ; prend un `ResponseInterface` |
| nouveaux | — | `buildUrl()`, `isFinalUnauthorized()`, `readRetryAfter()`, `toApiResponseException()` |

## 7. Secrets

`var_dump()` et `print_r()` d'un client affichent désormais `***` à la place de la clé privée et du jeton, et
`serialize()` lève une `LogicException`. Si vous mettiez un client en cache en le sérialisant, reconstruisez-le plutôt
depuis le keyfile.
