# Cycle de vie du token

`M2MApiClient` gère l'acquisition, la mise en cache, le rafraîchissement et le retry sur 401 de façon transparente. Cette page documente la séquence exacte pour que vous puissiez débugger les cas limites ou bâtir des attentes en termes de capacité / observabilité.

## Séquence bout-en-bout

```
Code consommateur            M2MApiClient                  Fournisseur d'identité      API ressource
     │                            │                               │                          │
     │  ── get('/widgets') ────▶  │                               │                          │
     │                            │ buildUrl('/widgets')          │                          │
     │                            │ ── getToken() ──┐             │                          │
     │                            │                 │             │                          │
     │                            │ cache miss ?    │             │                          │
     │                            │                 ▼             │                          │
     │                            │  signe l'assertion JWT bearer │                          │
     │                            │ ── POST {issuer}{tokenPath} ▶                            │
     │                            │                              │                           │
     │                            │ ◀───────── 200 + access_token + expires_in ───────────── │
     │                            │ cache token + cachedExpiresAt                            │
     │                            │ ── doRequest(GET {apiBaseUrl}/widgets, Bearer ──────▶    │
     │                            │                                                          │
     │                            │ ◀────────── 200 + corps JSON ──────────────────────────  │
     │  ◀──── tableau décodé ──── │                                                          │
```

`buildUrl()` passe en premier : le chemin doit commencer par un seul `/`, et l'URL obtenue doit garder le schéma, l'hôte et le port de `apiBaseUrl`. Sinon une `InvalidArgumentException` est levée avant qu'aucun token ne soit demandé ni aucune requête envoyée.

## L'échange de token

Le client implémente l'autorisation par assertion JWT bearer (`grant_type=urn:ietf:params:oauth:grant-type:jwt-bearer`, [RFC 7523 §2.1](https://datatracker.ietf.org/doc/html/rfc7523#section-2.1)). Il envoie en POST un corps form-encoded portant `grant_type`, `scope` et `assertion` à `{issuer}{tokenPath}`.

L'assertion est un JWT RS256 signé avec la clé privée du keyfile, son en-tête `kid` valant `keyId` :

| Claim | Valeur                                                                                        |
|-------|-----------------------------------------------------------------------------------------------|
| `iss` | `userId` s'il est présent, sinon `clientId`.                                                  |
| `sub` | Identique à `iss`.                                                                            |
| `aud` | L'URL `issuer` résolue.                                                                       |
| `iat` | Maintenant moins `CLOCK_SKEW_SECONDS` (5 s), pour qu'une horloge cliente un peu en avance sur celle de l'IdP ne soit pas refusée. |
| `exp` | Maintenant plus `ASSERTION_TTL_SECONDS` (60 s).                                               |

La requête au token endpoint ne suit **aucune redirection** (`allow_redirects => false`) : l'assertion signée ne quitte jamais l'hôte du fournisseur d'identité. La réponse de l'IdP est lue ainsi :

| Réponse de l'IdP                                    | Résultat                                                       |
|-----------------------------------------------------|----------------------------------------------------------------|
| `200` avec un `access_token`                        | Token mis en cache avec son `expires_in` (`DEFAULT_TOKEN_TTL` s'il manque). |
| `200` sans `access_token`                           | `IdentityProviderUnavailableException`.                        |
| `3xx` (redirection), `429`, `5xx`                   | `IdentityProviderUnavailableException`, avec `getStatusCode()` et `getRetryAfter()`. |
| Injoignable (DNS, TLS, timeout)                     | `IdentityProviderUnavailableException`, l'erreur Guzzle en `previous`. |
| Tout autre statut (`400`, `401`, `403`, …)          | `KeyfileInvalidException` — l'IdP refuse l'assertion.          |
| La clé privée ne peut pas signer                    | `KeyfileInvalidException`, avant tout envoi.                   |

## Rafraîchissement proactif

Le token caché est réutilisé pour chaque appel jusqu'à **`REFRESH_SAFETY_MARGIN` secondes avant son expiration dure** (défaut : 60 s). Le cache vit en mémoire, dans l'instance du client : deux instances, ou deux processus PHP, font chacun leur propre échange.

Concrètement, si l'IdP retourne `expires_in: 3600`, le cache est valide pendant ~3540 secondes (59 minutes), puis le prochain appel déclenche un nouvel échange.

```php
// Premier appel : cache miss → échange IdP + appel API
$client->get( '/widgets' ) ;

// Appels suivants dans la fenêtre de cache : appel API uniquement
$client->get( '/widgets' ) ;
$client->get( '/widgets' ) ;
// …

// Juste avant expiration : cache miss → échange IdP + appel API
$client->get( '/widgets' ) ;
```

La marge de sécurité de 60 secondes protège contre les dérives d'horloge entre l'hôte consommateur et l'IdP. Gardez les horloges système synchronisées (NTP) : la marge est une constante de classe lue par `self::`, une sous-classe ne peut donc pas la changer.

## Retry réactif sur 401

Même avec le rafraîchissement proactif, un token caché peut être rejeté par l'API ressource pour plusieurs raisons :

- **Rotation de clé côté serveur** — l'administrateur a effectué une rotation de la clé M2M et la précédente est désormais invalide.
- **Désactivation / suppression du service** — le service M2M a été désactivé ou supprimé (quand l'API nomme cette cause par un `reason` final, il n'y a pas de retry — voir plus bas).
- **Révocation prématurée** — le token a été explicitement révoqué côté IdP (par ex. réponse à une compromission).
- **Dérive d'horloge** — la validation `iat`/`exp` côté API ressource est plus stricte que la marge de sécurité côté consommateur.
- **Hoquet IdP** — l'IdP a émis un token mais la réplication de son session-store est en retard.

Quand l'API ressource retourne **HTTP 401**, `M2MApiClient` lit d'abord le `reason` du corps d'erreur JSON :

- Quand le `reason` fait partie de `M2MApiClient::FINAL_UNAUTHORIZED_REASONS` (`account_disabled`, `service_expired`, `service_inactive`), l'API refuse l'identité M2M elle-même et un token neuf n'y changerait rien. Une `ApiResponseException` portant ce reason est levée aussitôt — pas de nouvel échange.
- Sinon, le client :
  1. Invalide le token caché (`cachedToken = null`, `cachedExpiresAt = 0`).
  2. Appelle à nouveau `getToken()` — ce qui effectue **un** échange neuf contre l'IdP.
  3. Rejoue la requête originale avec le Bearer fraîchement obtenu.

Si le rejeu retourne aussi **HTTP 401** (et que son `reason` n'est pas final), le keyfile lui-même n'est plus accepté : deux tokens neufs distincts ont été refusés de suite. Une `KeyfileInvalidException` est levée, la seconde `ApiResponseException` en `previous`, pour que l'opérateur réagisse (demander un keyfile neuf à l'administrateur de l'API).

Ces trois codes ne sont pas un standard OAuth2 : ce sont les valeurs par défaut de la bibliothèque. Pour reconnaître les codes d'une autre API, surchargez le hook protégé `isFinalUnauthorized( ?string $reason ) :bool` — voir [advanced/extending-the-client.md](advanced/extending-the-client.md).

## Ce qui NE déclenche PAS de rafraîchissement

Seul HTTP 401 déclenche le refresh-and-retry. Chaque requête à l'API part avec `http_errors => false`, quelle que soit la configuration du client Guzzle injecté : le client lit le statut lui-même. Les autres cas :

| Résultat                        | Comportement                                                                                       |
|---------------------------------|----------------------------------------------------------------------------------------------------|
| HTTP 2xx                        | Enveloppe JSON décodée retournée à l'appelant (un tableau vide quand le corps n'est pas un objet JSON). |
| HTTP 3xx                        | Suivie ou non selon le réglage `allow_redirects` du client Guzzle ; une réponse qui n'est toujours pas un 2xx lève `ApiResponseException`. |
| HTTP 4xx (hors 401)             | `ApiResponseException` — `getStatusCode()`, `getReason()`, `getDetails()`, `getBody()`.            |
| HTTP 429, 502, 503, 504         | `ApiResponseException` avec `isRetryable()` à true et `getRetryAfter()` lu dans `Retry-After`. L'appelant décide quand réessayer. |
| HTTP 500 et autres 5xx          | `ApiResponseException`, `isRetryable()` à false.                                                   |
| HTTP 401 avec un `reason` final | `ApiResponseException` levée aussitôt (voir plus haut).                                            |
| Erreur réseau sur l'appel API   | `GuzzleException` de Guzzle levée (timeout, échec DNS, échec handshake TLS, …).                    |
| IdP rejette à l'échange         | `KeyfileInvalidException` levée immédiatement (pas de retry — un nouvel échange échouerait également). |
| IdP indisponible à l'échange    | `IdentityProviderUnavailableException` levée immédiatement — le keyfile n'est pas en cause.        |

Cette séparation est intentionnelle : un refresh-and-retry sur 5xx ou 403 masquerait l'échec réel et gaspillerait un aller-retour IdP.

## Hooks d'observabilité

Pour journaliser chaque échange de token (ou chaque appel API), injectez un client Guzzle avec un middleware de logging et utilisez-le pour les deux — voir [advanced/http-client-injection.md](advanced/http-client-injection.md).

Pour le timing par requête, héritez de `M2MApiClient` et surchargez `doRequest()` — voir [advanced/extending-the-client.md](advanced/extending-the-client.md).

## Constantes liées

| Constante                                  | Défaut               | Rôle                                                                          |
|--------------------------------------------|----------------------|-------------------------------------------------------------------------------|
| `M2MApiClient::ASSERTION_TTL_SECONDS`      | `60`                 | Durée de vie de l'assertion JWT bearer envoyée au token endpoint.             |
| `M2MApiClient::CLOCK_SKEW_SECONDS`         | `5`                  | Secondes dont le `iat` de l'assertion est placé dans le passé.                |
| `M2MApiClient::DEFAULT_TOKEN_TTL`          | `3600`               | TTL de repli quand l'IdP omet `expires_in` dans sa réponse.                   |
| `M2MApiClient::REFRESH_SAFETY_MARGIN`      | `60`                 | Rafraîchir le token caché ce nombre de secondes avant son expiration dure.    |
| `M2MApiClient::DEFAULT_TOKEN_PATH`         | `/oauth/v2/token`    | Path par défaut du token endpoint sur l'hôte issuer (convention Zitadel).     |
| `M2MApiClient::DEFAULT_CONNECT_TIMEOUT`    | `5`                  | Secondes accordées à l'ouverture de la connexion, dans le client Guzzle par défaut. |
| `M2MApiClient::DEFAULT_TIMEOUT`            | `15`                 | Secondes accordées à une requête entière, dans le client Guzzle par défaut.   |
| `M2MApiClient::FINAL_UNAUTHORIZED_REASONS` | `account_disabled`, `service_expired`, `service_inactive` | Reasons de `401` jamais réessayés. |
| `ApiResponseException::RETRYABLE_STATUSES` | `429`, `502`, `503`, `504` | Statuts pour lesquels `isRetryable()` retourne `true`.                  |
