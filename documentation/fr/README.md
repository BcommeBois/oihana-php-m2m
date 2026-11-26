# Oihana PHP M2M — Documentation (Français)

> Client HTTP machine-à-machine (M2M) léger et conforme OIDC, pour APIs protégées par JWT.

## Sommaire

### Démarrage

- [Démarrage rapide](getting-started.md) — installation + premier appel en moins de 2 minutes.
- [Format du keyfile](keyfile-format.md) — référence complète des champs et considérations de sécurité.

### Mise à niveau

- [Passer de la 1.x à la 2.0](upgrading.md) — les changements incompatibles de la 2.0 et comment adapter votre code (2.0 → 2.1 : rien à faire).

### Comportement à l'exécution

- [Cycle de vie du token](token-lifecycle.md) — cache, cache partagé entre processus (PSR-16), rafraîchissement proactif, retry réactif sur 401.
- [Gestion des erreurs](error-handling.md) — catalogue des exceptions et actions de récupération recommandées.

### Bonnes pratiques

- [Astuces & bonnes pratiques](tips.md) — les constantes typées livrées avec la bibliothèque, pour éviter les magic strings ; `oihana/php-enums` et ses voisines en compléments optionnels.

### Avancé

- [Étendre le client](advanced/extending-the-client.md) — héritage pour instrumentation, en-têtes personnalisés, enveloppes non-JSON.
- [Injection de client HTTP](advanced/http-client-injection.md) — middlewares Guzzle (logs, retry-on-5xx, télémétrie).
- [Fournisseurs d'identité non-Zitadel](advanced/non-zitadel-idps.md) — adapter `tokenPath` et `scope` pour Auth0, Keycloak, …

## Autres langues

- 🇬🇧 [English documentation](../en/README.md)
