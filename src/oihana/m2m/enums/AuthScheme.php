<?php

namespace oihana\m2m\enums ;

/**
 * HTTP authentication schemes used as the first token of the `Authorization`
 * header (RFC 7235).
 *
 * @package oihana\m2m\enums
 * @author  Marc Alcaraz
 */
class AuthScheme
{
    /**
     * The `Bearer` scheme of an OAuth 2.0 access token (RFC 6750).
     */
    public const string BEARER = 'Bearer' ;

    /**
     * Returns the scheme followed by a single space, ready to prefix a token
     * in an `Authorization` header.
     *
     * @param string $scheme One of the class constants.
     *
     * @return string The prefix, e.g. `Bearer `.
     */
    public static function prefix( string $scheme ) :string
    {
        return $scheme . ' ' ;
    }
}
