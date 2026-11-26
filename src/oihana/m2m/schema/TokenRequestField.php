<?php

namespace oihana\m2m\schema ;

/**
 * Form field names sent in the `application/x-www-form-urlencoded` body of a
 * request to the OAuth 2.0 token endpoint.
 *
 * @package oihana\m2m\schema
 * @author  Marc Alcaraz
 */
class TokenRequestField
{
    /**
     * The signed JWT bearer assertion (RFC 7523 §2.1).
     */
    public const string ASSERTION = 'assertion' ;

    /**
     * The grant type of the request.
     */
    public const string GRANT_TYPE = 'grant_type' ;

    /**
     * The requested scope.
     */
    public const string SCOPE = 'scope' ;
}
