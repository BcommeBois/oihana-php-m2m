<?php

namespace oihana\m2m\schema ;

/**
 * Field names of the keyfile JSON document used to bootstrap an M2M client
 * (RSA private key + connection metadata).
 *
 * @package oihana\m2m\schema
 * @author  Marc Alcaraz
 */
class Keyfile
{
    /**
     * The base URL of the resource API.
     */
    public const string API_BASE_URL = 'apiBaseUrl' ;

    /**
     * The audience the access token is issued for.
     */
    public const string AUDIENCE = 'audience' ;

    /**
     * The client identifier of a legacy application keyfile.
     */
    public const string CLIENT_ID = 'clientId' ;

    /**
     * The issuer URL of the identity provider.
     */
    public const string ISSUER = 'issuer' ;

    /**
     * The PEM-encoded RSA private key. 🔒 A secret.
     */
    public const string KEY = 'key' ;

    /**
     * The identifier of the key, sent as the `kid` header of the assertion.
     */
    public const string KEY_ID = 'keyId' ;

    /**
     * The OAuth 2.0 scope requested at the token endpoint.
     */
    public const string SCOPE = 'scope' ;

    /**
     * The kind of keyfile (e.g. `serviceaccount`).
     */
    public const string TYPE = 'type' ;

    /**
     * The identifier of the machine user.
     */
    public const string USER_ID = 'userId' ;
}
