<?php

namespace oihana\m2m\enums ;

/**
 * Standard HTTP header names used by the M2M client.
 *
 * @package oihana\m2m\enums
 * @author  Marc Alcaraz
 */
class HttpHeader
{
    /**
     * The media types the client accepts in the response.
     */
    public const string ACCEPT = 'Accept' ;

    /**
     * The credentials of the request : `Bearer <access_token>`.
     */
    public const string AUTHORIZATION = 'Authorization' ;

    /**
     * How long to wait before a new attempt, on a `429` or a `503` (RFC 9110 §10.2.3).
     */
    public const string RETRY_AFTER = 'Retry-After' ;
}
