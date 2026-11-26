# Oihana PHP M2M — Documentation (English)

> Lightweight, OIDC-compliant Machine-to-Machine HTTP client for APIs protected by JWT.

## Index

### Getting started

- [Getting started](getting-started.md) — install + first call in under 2 minutes.
- [Keyfile format](keyfile-format.md) — full field reference, security considerations.

### Upgrading

- [Upgrading from 1.x to 2.0](upgrading.md) — the breaking changes of 2.0 and how to adapt your code (2.0 → 2.1 : nothing to do).

### Runtime behaviour

- [Token lifecycle](token-lifecycle.md) — caching, the shared cache between processes (PSR-16), proactive refresh, reactive retry on 401.
- [Error handling](error-handling.md) — exception catalogue + recommended recovery actions.

### Best practices

- [Tips & best practices](tips.md) — the typed constants shipped with the library, to avoid magic strings ; `oihana/php-enums` and friends as optional add-ons.

### Advanced

- [Extending the client](advanced/extending-the-client.md) — subclassing for instrumentation, custom headers, non-JSON envelopes.
- [HTTP client injection](advanced/http-client-injection.md) — inject Guzzle middlewares (logging, retry-on-5xx, telemetry).
- [Non-Zitadel identity providers](advanced/non-zitadel-idps.md) — adapt `tokenPath` and scope for Auth0, Keycloak, …

## Other languages

- 🇫🇷 [Documentation française](../fr/README.md)
