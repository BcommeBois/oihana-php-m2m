<?php

namespace oihana\m2m\schema ;

/**
 * Field names read in the JSON body of an error answered by the resource API.
 *
 * Every field is optional : an API that answers another shape, or no JSON at
 * all, still raises an {@see \oihana\m2m\exceptions\ApiResponseException}, with
 * `null` reason and details.
 *
 * @package oihana\m2m\schema
 * @author  Marc Alcaraz
 */
class ApiErrorField
{
    /**
     * The human-readable explanation of the error.
     */
    public const string DETAILS = 'details' ;

    /**
     * The short label of the error, read when `details` is missing.
     */
    public const string MESSAGE = 'message' ;

    /**
     * The stable code of the error, meant to be routed on (e.g. `service_expired`).
     */
    public const string REASON = 'reason' ;
}
