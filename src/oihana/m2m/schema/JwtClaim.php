<?php

namespace oihana\m2m\schema ;

/**
 * Standard JWT claim names (RFC 7519 §4.1) used when building the bearer
 * assertion sent to the token endpoint of the identity provider.
 *
 * @package oihana\m2m\schema
 * @author  Marc Alcaraz
 */
class JwtClaim
{
    /**
     * The recipient of the assertion : the issuer URL of the identity provider.
     */
    public const string AUDIENCE = 'aud' ;

    /**
     * The expiration time of the assertion.
     */
    public const string EXPIRES_AT = 'exp' ;

    /**
     * The issue time of the assertion.
     */
    public const string ISSUED_AT = 'iat' ;

    /**
     * The issuer of the assertion : the M2M identity itself.
     */
    public const string ISSUER = 'iss' ;

    /**
     * The subject of the assertion : the M2M identity itself.
     */
    public const string SUBJECT = 'sub' ;
}
