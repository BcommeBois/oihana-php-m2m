<?php

namespace oihana\m2m\exceptions ;

use Throwable ;

/**
 * Thrown when the token endpoint of the identity provider could not give an
 * answer about the keyfile : the network failed, the provider answered a `5xx`,
 * a `429`, a redirection, or a body that is not a token.
 *
 * 🔑 **The keyfile is not at fault.** Nothing was said about it : try again
 * later, after {@see self::getRetryAfter()} seconds when the provider gave a
 * delay. Asking for a new keyfile would not help.
 *
 * @package oihana\m2m\exceptions
 * @author  Marc Alcaraz
 * @since   2.0.0
 */
class IdentityProviderUnavailableException extends M2MException
{
    /**
     * Creates a new IdentityProviderUnavailableException instance.
     *
     * @param string         $message    The explanation.
     * @param int|null       $statusCode The HTTP status answered by the token endpoint, `null` when it could not be reached.
     * @param int|null       $retryAfter The delay in seconds the provider asked for (`Retry-After`), `null` when none.
     * @param Throwable|null $previous   The failure of the HTTP layer, if any.
     */
    public function __construct
    (
        string     $message ,
        ?int       $statusCode = null ,
        ?int       $retryAfter = null ,
        ?Throwable $previous   = null
    )
    {
        parent::__construct( $message , 0 , $previous ) ;

        $this->retryAfter = $retryAfter ;
        $this->statusCode = $statusCode ;
    }

    /**
     * The delay in seconds the provider asked for, `null` when none.
     */
    private ?int $retryAfter ;

    /**
     * The HTTP status answered by the token endpoint, `null` when it could not be reached.
     */
    private ?int $statusCode ;

    /**
     * Returns the delay in seconds the identity provider asked for before a new
     * attempt (`Retry-After`), or `null` when it gave none.
     *
     * @return int|null The delay in seconds.
     */
    public function getRetryAfter() :?int
    {
        return $this->retryAfter ;
    }

    /**
     * Returns the HTTP status answered by the token endpoint, or `null` when it
     * could not be reached at all.
     *
     * @return int|null The HTTP status.
     */
    public function getStatusCode() :?int
    {
        return $this->statusCode ;
    }
}
