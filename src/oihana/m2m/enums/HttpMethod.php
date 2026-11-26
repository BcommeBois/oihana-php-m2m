<?php

namespace oihana\m2m\enums ;

/**
 * HTTP request methods used by the M2M client.
 *
 * @package oihana\m2m\enums
 * @author  Marc Alcaraz
 */
class HttpMethod
{
    /**
     * The `DELETE` method.
     */
    public const string DELETE = 'DELETE' ;

    /**
     * The `GET` method.
     */
    public const string GET = 'GET' ;

    /**
     * The `PATCH` method.
     */
    public const string PATCH = 'PATCH' ;

    /**
     * The `POST` method.
     */
    public const string POST = 'POST' ;

    /**
     * The `PUT` method.
     */
    public const string PUT = 'PUT' ;
}
