<?php

namespace oihana\m2m\exceptions ;

use Throwable ;

/**
 * Thrown when the resource API answers something else than a `2xx` : a refusal
 * (`401`, `403`), a missing resource (`404`), an invalid request (`400`), a
 * rate limit (`429`) or a failure (`5xx`), a JSON error body or an HTML page.
 *
 * When the API answers a JSON error body, its `reason` (a stable code, meant to
 * be routed on) and its `details` (a human-readable explanation) are kept. Both
 * are `null` otherwise.
 *
 * {@see self::isRetryable()} tells a refusal, which a new attempt does not change,
 * from an unavailability, which it may.
 *
 * @package oihana\m2m\exceptions
 * @author  Marc Alcaraz
 * @since   2.0.0
 */
class ApiResponseException extends M2MException
{
    /**
     * Creates a new ApiResponseException instance.
     *
     * @param int            $statusCode The HTTP status answered by the API.
     * @param string|null    $reason     The `reason` of the JSON error body, `null` when none.
     * @param string|null    $details    The `details` (or `message`) of the JSON error body, `null` when none.
     * @param int|null       $retryAfter The delay in seconds the API asked for (`Retry-After`), `null` when none.
     * @param string         $body       The raw body of the answer, as received.
     * @param Throwable|null $previous   The previous throwable, if any.
     */
    public function __construct
    (
        int        $statusCode ,
        ?string    $reason     = null ,
        ?string    $details    = null ,
        ?int       $retryAfter = null ,
        string     $body       = '' ,
        ?Throwable $previous   = null
    )
    {
        $message = "The API answered HTTP $statusCode"
                 . ( $reason  !== null ? " ($reason)" : '' )
                 . ( $details !== null ? ": $details" : '' ) ;

        parent::__construct( $message , $statusCode , $previous ) ;

        $this->body       = $body ;
        $this->details    = $details ;
        $this->reason     = $reason ;
        $this->retryAfter = $retryAfter ;
        $this->statusCode = $statusCode ;
    }

    /**
     * The HTTP statuses a new attempt may change : too many requests, and the
     * unavailabilities of a gateway or of the service itself.
     */
    public const array RETRYABLE_STATUSES = [ 429 , 502 , 503 , 504 ] ;

    /**
     * The raw body of the answer.
     */
    private string $body ;

    /**
     * The `details` of the JSON error body.
     */
    private ?string $details ;

    /**
     * The `reason` of the JSON error body.
     */
    private ?string $reason ;

    /**
     * The delay in seconds the API asked for.
     */
    private ?int $retryAfter ;

    /**
     * The HTTP status answered by the API.
     */
    private int $statusCode ;

    /**
     * Returns the raw body of the answer, as received : a JSON error body, an HTML
     * page, or nothing.
     *
     * @return string The raw body.
     */
    public function getBody() :string
    {
        return $this->body ;
    }

    /**
     * Returns the human-readable explanation of the JSON error body (`details`,
     * or `message` when `details` is missing), or `null` when none. Not meant to
     * be routed on : it may change without notice.
     *
     * @return string|null The explanation.
     */
    public function getDetails() :?string
    {
        return $this->details ;
    }

    /**
     * Returns the stable code of the JSON error body (`reason`), or `null` when
     * none. This is the value to route on.
     *
     * @return string|null The reason code.
     */
    public function getReason() :?string
    {
        return $this->reason ;
    }

    /**
     * Returns the delay in seconds the API asked for before a new attempt
     * (`Retry-After`), or `null` when it gave none.
     *
     * @return int|null The delay in seconds.
     */
    public function getRetryAfter() :?int
    {
        return $this->retryAfter ;
    }

    /**
     * Returns the HTTP status answered by the API.
     *
     * @return int The HTTP status.
     */
    public function getStatusCode() :int
    {
        return $this->statusCode ;
    }

    /**
     * Indicates whether a new attempt may succeed : `true` for `429`, `502`,
     * `503` and `504`. A refusal (`401`, `403`) or an invalid request (`400`)
     * gives the same answer again.
     *
     * @return bool `true` when the same request may be sent again later.
     */
    public function isRetryable() :bool
    {
        return in_array( $this->statusCode , self::RETRYABLE_STATUSES , true ) ;
    }
}
