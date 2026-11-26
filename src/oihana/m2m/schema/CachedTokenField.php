<?php

namespace oihana\m2m\schema ;

/**
 * Field names of the entry the client writes in a shared cache : the access
 * token and the moment it stops being usable, so that another process knows
 * when to renew it.
 *
 * @package oihana\m2m\schema
 * @author  Marc Alcaraz
 */
class CachedTokenField
{
    /**
     * The Unix timestamp (seconds, UTC) at which the access token expires.
     */
    public const string EXPIRES_AT = 'expiresAt' ;

    /**
     * The access token.
     */
    public const string TOKEN = 'token' ;
}
