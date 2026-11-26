<?php

namespace oihana\m2m\schema ;

/**
 * Values sent to the OAuth 2.0 token endpoint.
 *
 * @package oihana\m2m\schema
 * @author  Marc Alcaraz
 */
class TokenRequestValue
{
    /**
     * The scope requested when neither the keyfile nor the constructor provides one.
     */
    public const string DEFAULT_SCOPE = 'openid' ;

    /**
     * The JWT bearer authorization grant (RFC 7523 §2.1).
     */
    public const string GRANT_JWT_BEARER = 'urn:ietf:params:oauth:grant-type:jwt-bearer' ;
}
