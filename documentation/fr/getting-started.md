# Démarrage rapide

Ce guide vous emmène d'un `composer require` neuf à un appel API authentifié réussi en moins de 2 minutes.

## Pré-requis

- **PHP 8.4+** avec les extensions `json` et `openssl` activées (elles le sont en général par défaut).
- **Composer** installé localement.
- Un **keyfile JSON** pour un compte de service M2M, fourni par l'administrateur de l'API. Voir [keyfile-format.md](keyfile-format.md) pour le schéma.
- L'**URL de base** de l'API, l'**URL de l'émetteur** (issuer) de l'IdP, et le **scope OAuth2** demandé. Les keyfiles modernes les portent déjà — vous n'en avez besoin qu'avec un keyfile legacy ou pour les surcharger à l'exécution.

La bibliothèque installe deux paquets : `firebase/php-jwt` (pour signer l'assertion) et `guzzlehttp/guzzle` (pour le dialogue HTTP), plus les interfaces PSR-16 (`psr/simple-cache`) pour le cache partagé facultatif.

## Étape 1 — Installer

```shell
composer require oihana/php-m2m:^2.0
```

Vous venez d'une version 1.x ? Voir [upgrading.md](upgrading.md).

## Étape 2 — Stocker le keyfile en sécurité

Sauvegardez le keyfile JSON hors de votre arborescence versionnée, avec des permissions restrictives :

```shell
mkdir -p /etc/my-service/secrets
mv ~/Downloads/m2m-keyfile.json /etc/my-service/secrets/m2m-keyfile.json
chmod 600 /etc/my-service/secrets/m2m-keyfile.json
```

En déploiement conteneurisé, montez le keyfile comme un secret en lecture seule (Kubernetes `Secret`, secret Docker swarm, AWS Secrets Manager, Vault, …) — ne l'intégrez jamais dans l'image.

## Étape 3 — Construire le client

```php
<?php

use oihana\m2m\M2MApiClient;

$client = M2MApiClient::fromKeyfile( '/etc/my-service/secrets/m2m-keyfile.json' ) ;
```

La factory lit le JSON, valide les champs obligatoires (`key`, `keyId`, et l'un de `userId` / `clientId`), et résout `issuer` / `apiBaseUrl` / `scope` à partir du contenu du keyfile.

`issuer` et `apiBaseUrl` doivent être des URL absolues en `https://` : toute autre forme lève une `InvalidArgumentException` à la construction, avant qu'aucune requête ne parte.

## Étape 4 — Appeler l'API

```php
// GET — lister des ressources
$widgets = $client->get( '/widgets' ) ;

// POST — créer une ressource
$created = $client->post( '/widgets' , [ 'name' => 'Model A widget' , 'price' => 9.99 ] ) ;

// PATCH — mise à jour partielle
$updated = $client->patch( '/widgets/42' , [ 'price' => 12.50 ] ) ;

// PUT — remplacement complet
$replaced = $client->put( '/widgets/42' , [ 'name' => 'Model B widget' , 'price' => 14.00 ] ) ;

// DELETE — supprimer une ressource
$client->delete( '/widgets/42' ) ;
```

Tous les verbes retournent l'**enveloppe JSON décodée** d'une réponse `2xx` sous forme d'`array<string, mixed>` associatif. Un tableau vide est retourné quand le corps n'est pas un objet JSON (par exemple pour une réponse `204 No Content`). Toute réponse qui n'est pas un `2xx` lève une `ApiResponseException` — voir l'étape 5.

Un chemin doit commencer par un seul `/` et ne contenir aucun antislash (`/widgets`, pas `widgets`, `//autre-hote/…` ni `https://…`). Le client refuse toute autre forme par une `InvalidArgumentException` avant d'attacher le Bearer : le token ne quitte jamais l'hôte de l'API.

## Étape 5 — Gérer les erreurs

Tout échec levé volontairement par le client hérite de `oihana\m2m\exceptions\M2MException`. Attrapez les trois classes concrètes pour distinguer un keyfile mort, une panne du fournisseur d'identité et un refus de l'API :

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
    // Le keyfile est refusé : l'IdP a répondu un 4xx à l'assertion, la clé privée ne peut
    // pas signer, ou l'API a refusé deux tokens neufs distincts de suite.
    // Action : demander un keyfile neuf à l'administrateur de l'API.
    error_log( 'M2M keyfile invalide : ' . $e->getMessage() ) ;
}
catch( IdentityProviderUnavailableException $e )
{
    // L'IdP est injoignable, a répondu un 5xx / 429 / une redirection, ou un 200 sans token.
    // Le keyfile n'est PAS en cause. Action : réessayer plus tard, après getRetryAfter() secondes s'il est connu.
    error_log( 'Fournisseur d\'identité M2M indisponible : ' . $e->getMessage() ) ;
}
catch( ApiResponseException $e )
{
    // L'API a répondu autre chose qu'un 2xx : 403, 404, 422, 5xx, …
    // getStatusCode(), getReason() et getDetails() disent pourquoi ; isRetryable() vaut true pour 429 / 502 / 503 / 504.
    error_log( 'Refus de l\'API M2M : ' . $e->getMessage() ) ;
}
catch( GuzzleException $e )
{
    // Panne réseau sur l'appel à l'API (DNS, TLS, timeout). Réessayer plus tard.
    error_log( 'Panne réseau M2M : ' . $e->getMessage() ) ;
}
```

Voir [error-handling.md](error-handling.md) pour le catalogue complet des exceptions.

## Étape 6 — (Optionnel) Surcharger les champs à la construction

Pour des tests locaux, pointer un keyfile de staging vers une API différente :

```php
$client = M2MApiClient::fromKeyfile
(
    keyfilePath   : '/etc/my-service/secrets/staging-keyfile.json' ,
    apiBaseUrl    : 'http://localhost:8000' ,
    allowInsecure : true    // 🚨 tests locaux uniquement — jamais en production
) ;
```

Même syntaxe pour `$issuer`, `$scope`, `$tokenPath`, et `$http` (un client Guzzle pré-configuré).

`allowInsecure : true` est obligatoire dès que l'issuer ou l'URL de base de l'API est en `http://`. Ne l'activez jamais en production : l'assertion signée et le token d'accès circuleraient en clair.

## Étape 7 — (Optionnel) Pré-chauffer le cache de token

Utile pour les smoke tests, les health checks, ou pour valider l'échange IdP indépendamment de tout appel API :

```php
$accessToken = $client->getToken() ;  // déclenche l'échange IdP (ou retourne le token caché)
```

Le token retourné peut aussi être passé à une bibliothèque HTTP tierce si vous avez besoin d'un appel ponctuel hors de `M2MApiClient`.

## Étape 8 — (Optionnel) Partager le token entre processus

Une tâche planifiée (un processus, beaucoup d'appels) n'a besoin de rien de plus : le client réutilise son token pendant ~59 minutes. Une **application web** sous PHP-FPM construit un nouveau client à chaque requête : sans cache partagé, chaque requête fait son propre échange de token. Passez un cache PSR-16 propre au serveur :

```php
use Symfony\Component\Cache\Adapter\ApcuAdapter ;
use Symfony\Component\Cache\Psr16Cache ;

$client = M2MApiClient::fromKeyfile
(
    '/etc/acme/keyfile.json' ,
    cache : new Psr16Cache( new ApcuAdapter( 'm2m' ) )
) ;
```

Le cache contient le token d'accès en clair : jamais un cache partagé avec d'autres applications. Voir [token-lifecycle.md](token-lifecycle.md#partager-le-token-entre-processus).

## Garder le client hors des logs et des caches

Le client détient une clé privée et, une fois pré-chauffé, un token d'accès. Il les protège de lui-même :

- `var_dump()` et `print_r()` affichent `***` (`M2MApiClient::MASK`) à la place de la clé privée et du token caché ;
- l'argument keyfile porte `#[\SensitiveParameter]` : il n'apparaît pas dans les traces de pile ;
- `serialize()` lève une `LogicException` — ne placez pas le client en session ni en cache, reconstruisez-le là où vous en avez besoin ; pour garder le token entre deux requêtes, passez un cache partagé (étape 8).

## Suite

- Apprenez le [schéma complet du keyfile](keyfile-format.md).
- Comprenez le [cycle de vie du token](token-lifecycle.md) (fenêtre de cache + politique de retry sur 401).
- Adaptez le client à votre IdP — voir [fournisseurs d'identité non-Zitadel](advanced/non-zitadel-idps.md).
- Ajoutez de l'observabilité — voir [injection de client HTTP](advanced/http-client-injection.md) pour les middlewares Guzzle.
