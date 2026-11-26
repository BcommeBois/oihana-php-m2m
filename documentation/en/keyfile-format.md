# Keyfile format

The **keyfile** is a JSON document that authenticates an M2M (machine-to-machine) service account against an OAuth2 / OIDC identity provider. It is generated **once** by the API administrator at service creation (or key rotation), handed to the M2M consumer, and **never** persisted server-side.

The keyfile is **auto-sufficient**: it carries both the cryptographic material (RSA private key + key ID) and the connection metadata (issuer URL, API base URL, OAuth2 scope) so a third-party developer can connect to the API without any additional configuration.

## JSON schema

```json
{
    "type":        "serviceaccount",
    "keyId":       "303384786189271040",
    "key":         "-----BEGIN RSA PRIVATE KEY-----\n…\n-----END RSA PRIVATE KEY-----\n",
    "userId":      "303384547813785600",
    "clientId":    null,
    "issuer":      "https://my-org.zitadel.cloud",
    "audience":    "303380000000000000",
    "scope":       "openid profile urn:zitadel:iam:org:project:id:303380000000000000:aud",
    "apiBaseUrl":  "https://api.example.com"
}
```

## Field reference

| Field        | Required | Origin              | Description                                                                                                            |
|--------------|----------|---------------------|------------------------------------------------------------------------------------------------------------------------|
| `key`        | ✅       | IdP                 | RSA private key in PEM format. Used to sign the JWT bearer assertion.                                                  |
| `keyId`      | ✅       | IdP                 | Identifies this specific key on the IdP side. Becomes the `kid` of the JWT header.                                     |
| `userId`     | ⚠️\*     | IdP                 | The IdP user identifier (= the `sub` claim of the resulting access token). Modern service-account flow.                |
| `clientId`   | ⚠️\*     | IdP                 | OAuth2 clientId of a registered application. Legacy API-app flow. Used as `iss` and `sub` of the JWT bearer assertion. |
| `type`       | ⚪        | IdP                 | Optional informational field (e.g. `serviceaccount`).                                                                  |
| `issuer`     | ✅       | API (auto-injected) | The IdP issuer URL (e.g. `https://my-org.zitadel.cloud`). Used to derive the token endpoint as `{issuer}{tokenPath}`, and as the `aud` of the JWT bearer assertion. Must be `https://`. |
| `apiBaseUrl` | ✅       | API (auto-injected) | The base URL of the resource API. Concatenated with the request path on each call. Must be `https://`.                 |
| `scope`      | ⚪        | API (auto-injected) | The OAuth2 scope to request at the token endpoint. Falls back to `openid` when omitted.                                |
| `audience`   | ⚪        | API (auto-injected) | The audience expected in the access token (typically the IdP project identifier). Informational at the client level : the client does not read it. |

\* **At least one of `userId` or `clientId`** must be present. `userId` is the modern Zitadel Service User identifier; `clientId` is the legacy OAuth-registered API application identifier. When both are present, `userId` wins.

Every field name is available as a typed constant of `oihana\m2m\schema\Keyfile` (`Keyfile::KEY`, `Keyfile::KEY_ID`, `Keyfile::USER_ID`, `Keyfile::CLIENT_ID`, `Keyfile::ISSUER`, `Keyfile::API_BASE_URL`, `Keyfile::SCOPE`, `Keyfile::AUDIENCE`, `Keyfile::TYPE`).

## Override at runtime

Any of `issuer`, `apiBaseUrl`, `scope`, and the (separate) `tokenPath` can be overridden via the constructor without modifying the keyfile JSON on disk — useful for local testing:

```php
use oihana\m2m\M2MApiClient;

$client = M2MApiClient::fromKeyfile
(
    keyfilePath   : '/secrets/staging-keyfile.json' ,
    apiBaseUrl    : 'http://localhost:8000' ,     // override apiBaseUrl
    allowInsecure : true                          // 🚨 required for an http:// URL — local tests only
) ;
```

Without `allowInsecure : true`, an `http://` issuer or API base URL is refused. Never set it in production : the signed assertion and the access token would travel in clear.

## Validation

The constructor enforces the following invariants and throws `RuntimeException` otherwise:

- `key` must be present and non-empty.
- `keyId` must be present and non-empty.
- At least one of `userId` or `clientId` must be present and non-empty.
- `issuer` must be resolvable (either from the keyfile or from the constructor override).
- `apiBaseUrl` must be resolvable (either from the keyfile or from the constructor override).

It then throws an `InvalidArgumentException` when `issuer` or `apiBaseUrl` is not an absolute `https://` URL (or `http://` with `allowInsecure : true`).

`fromKeyfile()` also throws a `RuntimeException` when the file cannot be read or does not hold a JSON object.

Trailing slashes on `issuer` and `apiBaseUrl` are stripped automatically so concatenation never produces a double slash.

## Security considerations

- **The key is sensitive.** Treat the keyfile with the same care as a private SSH key or a database password.
- **Never commit it to version control.** Add `*-keyfile.json` (or your project's secret-naming convention) to `.gitignore`.
- **Restrict file permissions.** `chmod 600` (Unix) or equivalent ACL on Windows.
- **Use a secret manager in production.** Kubernetes `Secret`, AWS Secrets Manager, HashiCorp Vault, …
- **The client masks it.** `var_dump()` and `print_r()` of an `M2MApiClient` show `***` in place of the `key` (and of the cached access token) ; the keyfile argument of the constructor carries `#[\SensitiveParameter]`, so it stays out of stack traces ; `serialize()` throws a `LogicException`. Your own code must take the same care with the decoded array.
- **Rotate periodically.** The API exposes a key-rotation endpoint — rotate the key and replace the keyfile on the consumer side. The previous key is invalidated immediately on rotation.
- **Detect compromise via the IdP audit log.** Each token exchange is logged on the IdP side; unusual `iat` patterns or unexpected source IPs indicate a leaked keyfile.

## Lifecycle

1. **Service creation** — the API administrator creates an M2M service. The API returns the keyfile JSON exactly once; if you don't save it, you'll need a key rotation.
2. **Distribution** — hand the keyfile to the M2M consumer through a secure channel (encrypted message, secret manager, …).
3. **Consumer use** — the consumer loads it via `M2MApiClient::fromKeyfile()` and starts calling the API.
4. **Rotation** — the administrator triggers a key rotation. A new keyfile is returned; the previous one stops working immediately.
5. **Deactivation / deletion** — the administrator deactivates or deletes the service. The next token exchange fails with `KeyfileInvalidException` ; while a cached token has not expired yet, the API may refuse the call first with a `401` whose `reason` is final (`account_disabled`, `service_expired`, `service_inactive`) — an `ApiResponseException`, see [token-lifecycle.md](token-lifecycle.md#reactive-401-retry).
