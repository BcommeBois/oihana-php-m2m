<?php

namespace oihana\m2m\schema ;

/**
 * JWT signing algorithm identifiers (RFC 7518).
 *
 * @package oihana\m2m\schema
 * @author  Marc Alcaraz
 */
class JWTAlgorithm
{
    /**
     * RSASSA-PKCS1-v1_5 with SHA-256 : the algorithm of the bearer assertion.
     */
    public const string RS256 = 'RS256' ;
}
