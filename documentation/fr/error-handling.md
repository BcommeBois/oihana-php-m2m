# Gestion des erreurs

Tout échec que `M2MApiClient` lève volontairement hérite de `oihana\m2m\exceptions\M2MException`. Attrapez la racine
pour tout traiter d'un coup, ou l'une de ses filles pour réagir à une seule cause.

## Catalogue des exceptions

| Exception | Quand elle est levée | Action recommandée |
|---|---|---|
| `KeyfileInvalidException` | Le fournisseur d'identité **refuse** l'assertion JWT bearer (un `4xx` au point d'échange : clé révoquée, expirée ou inconnue), la clé privée **ne peut pas signer**, ou l'API répond `401` deux fois de suite avec deux jetons neufs distincts. | Demander un nouveau keyfile. Réessayer avec le même ne sert à rien. |
| `IdentityProviderUnavailableException` | Le fournisseur d'identité **n'a pas pu répondre** : panne réseau, `5xx`, `429`, une redirection, ou un `200` sans jeton d'accès. `getStatusCode()` (ou `null` s'il est injoignable) et `getRetryAfter()`. | Réessayer plus tard, après `getRetryAfter()` secondes s'il est donné. **Le keyfile n'est pas en cause** : ne pas en demander un nouveau. |
| `ApiResponseException` | L'API ressource a répondu **autre chose qu'un `2xx`** : un refus, une ressource absente, une requête invalide, une limite de débit, une panne, un corps d'erreur JSON ou une page HTML. | Lire `getStatusCode()` et `getReason()`, puis voir le tableau plus bas. `isRetryable()` dit si une nouvelle tentative peut réussir. |
| `GuzzleHttp\Exception\GuzzleException` | Une panne réseau pendant l'appel à **l'API ressource** (DNS, délai dépassé, échange TLS, …). Non enveloppée. | Réessayer avec un délai croissant. Si ça persiste, vérifier la connectivité et l'état de l'API. |
| `InvalidArgumentException` | Un chemin de requête qui pourrait quitter l'hôte de l'API (il doit commencer par une seule `/`), ou un `issuer` / `apiBaseUrl` qui n'est pas une URL absolue en `https://`. Levée **avant** tout envoi. | Corriger le code appelant ou la configuration. |
| `RuntimeException` | Le keyfile est malformé à la construction (`key`, `keyId`, ou à la fois `userId` et `clientId` manquants ; `issuer` / `apiBaseUrl` introuvables), ou `fromKeyfile()` ne peut pas lire le fichier. | Corriger le keyfile ou fournir le champ manquant par le constructeur. |

## `ApiResponseException` en détail

Quand l'API répond un corps d'erreur JSON, l'exception en garde deux champs :

| Méthode | Ce qu'elle rend |
|---|---|
| `getStatusCode()` | Le code HTTP (`401`, `403`, `404`, `503`, …). |
| `getReason()` | Le champ `reason` du corps : un **code stable**, la valeur sur laquelle aiguiller. `null` si le corps n'en a pas. |
| `getDetails()` | Le champ `details` (ou `message` si `details` manque) : une explication lisible, qui peut changer sans préavis. |
| `getRetryAfter()` | L'en-tête `Retry-After`, en secondes, ou `null`. |
| `getBody()` | Le corps brut, tel que reçu (un corps d'erreur JSON, une page HTML, ou rien). |
| `isRetryable()` | `true` pour `429`, `502`, `503`, `504` : la même requête peut réussir plus tard. `false` pour un refus ou une requête invalide. |

Ce que veut dire un code, en général, et quoi faire :

| Code | Sens | Action |
|---|---|---|
| `400` | La requête est invalide (un paramètre hors bornes, par exemple). | Corriger la requête ; `getDetails()` dit ce qui ne va pas. |
| `401` avec une raison (ex. `service_inactive`, `service_expired`, `account_disabled`) | L'API refuse l'identité M2M elle-même : elle est désactivée, expirée, ou son propriétaire l'est. Un jeton neuf n'y changerait rien : le client ne **réessaie pas**. | Contacter l'administrateur de l'API : le service doit être réactivé ou renouvelé. |
| `403` | L'identité est connue mais pas autorisée : une permission manquante, ou une adresse d'appel non permise. | Vérifier les permissions du service, ou l'adresse depuis laquelle vous appelez. |
| `404` | La ressource n'existe pas. | Vérifier le chemin ou l'identifiant. |
| `429` | Trop de requêtes. | Attendre `getRetryAfter()` secondes. |
| `502`, `503`, `504` | L'API ou sa passerelle est indisponible pour l'instant. | Réessayer plus tard, après `getRetryAfter()` secondes s'il est donné. |
| `500` | Une erreur dans l'API. | La signaler à l'administrateur de l'API, avec l'heure de l'appel. |

Les codes de raison dépendent de l'API appelée : demandez-en la liste à son administrateur.

## Schéma d'appel défensif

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
        // 429 / 502 / 503 / 504 : prévoir un nouvel essai après $e->getRetryAfter() secondes.
    }
    else
    {
        // Un refus ou une requête invalide : réessayer donne la même réponse.
        $logger->error( 'M2M call refused' , [ 'status' => $e->getStatusCode() , 'reason' => $e->getReason() , 'details' => $e->getDetails() ] ) ;
    }
}
catch( IdentityProviderUnavailableException $e )
{
    // Le fournisseur d'identité est en panne : réessayer plus tard. Le keyfile est bon.
    $logger->warning( 'Identity provider unavailable' , [ 'status' => $e->getStatusCode() , 'retryAfter' => $e->getRetryAfter() ] ) ;
}
catch( KeyfileInvalidException $e )
{
    // Une action de l'exploitant est nécessaire : le keyfile est refusé.
    $logger->critical( 'M2M keyfile refused' , [ 'error' => $e->getMessage() ] ) ;
    throw $e ;
}
catch( GuzzleException $e )
{
    // Panne réseau avec l'API : réessayer avec un délai croissant.
    $logger->warning( 'M2M network failure' , [ 'error' => $e->getMessage() ] ) ;
}
```

## Pourquoi réessayer un `401` une fois, et pas toujours ?

La règle de relance distingue un **jeton périmé**, une **identité refusée** et un **keyfile mort** :

- **Un `401` sans raison définitive → cache vidé, nouvel échange, requête rejouée.** Le cas le plus courant est un jeton
  qui a expiré plus tôt que la marge ne le prévoyait. Un nouvel échange réussit presque toujours.
- **Un `401` dont la `reason` est définitive → `ApiResponseException` tout de suite.** L'API refuse l'identité elle-même
  (désactivée, expirée) : un nouveau jeton serait refusé de la même façon. La liste est
  `M2MApiClient::FINAL_UNAUTHORIZED_REASONS` ; surchargez `isFinalUnauthorized()` pour reconnaître les codes d'une autre
  API.
- **Deux `401` de suite avec deux jetons neufs distincts → `KeyfileInvalidException`.** L'`ApiResponseException`
  précédente est gardée dans `getPrevious()`.

## Ce qui a changé en 2.0

En 1.x, tout code autre que `401` revenait comme un tableau décodé — souvent vide — sans son code HTTP, et une panne du
fournisseur d'identité était annoncée comme un keyfile invalide. Voir [upgrading.md](upgrading.md).
