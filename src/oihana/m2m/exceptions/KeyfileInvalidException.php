<?php

namespace oihana\m2m\exceptions ;

/**
 * Thrown when the keyfile is refused : by the identity provider (the token
 * endpoint turns the JWT bearer assertion down with a `4xx`), by the RSA layer
 * (the private key cannot sign), or by the resource API (two consecutive `401`
 * with distinct fresh tokens).
 *
 * Hint to the operator : the key has likely been rotated, revoked or has
 * expired. Ask for a fresh keyfile. Retrying with the same one does not help.
 *
 * Not thrown when the identity provider cannot be reached or answers with a
 * `5xx` : that is an {@see IdentityProviderUnavailableException}.
 *
 * @package oihana\m2m\exceptions
 * @author  Marc Alcaraz
 */
class KeyfileInvalidException extends M2MException
{
}
