<?php

namespace oihana\m2m\schema ;

/**
 * Field names of the JSON body returned by the OAuth 2.0 token endpoint after
 * a successful exchange (RFC 6749 §5.1).
 *
 * @package oihana\m2m\schema
 * @author  Marc Alcaraz
 */
class TokenResponseField
{
    /**
     * The access token to send to the resource API.
     */
    public const string ACCESS_TOKEN = 'access_token' ;

    /**
     * The lifetime of the access token, in seconds.
     */
    public const string EXPIRES_IN = 'expires_in' ;
}
