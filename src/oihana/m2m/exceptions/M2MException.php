<?php

namespace oihana\m2m\exceptions ;

use RuntimeException ;

/**
 * The root of every exception the M2M client raises on purpose.
 *
 * Catch it to handle every failure of the client at once ; catch one of its
 * children to react to a single cause :
 * - {@see KeyfileInvalidException} — the keyfile is refused : ask for a new one ;
 * - {@see IdentityProviderUnavailableException} — the identity provider does not
 *   answer : try again later, the keyfile is not at fault ;
 * - {@see ApiResponseException} — the resource API answered something else than
 *   a `2xx` : read its status and its reason.
 *
 * A network failure on a call to the resource API is not wrapped : it surfaces as
 * the `GuzzleException` of the HTTP layer.
 *
 * @package oihana\m2m\exceptions
 * @author  Marc Alcaraz
 * @since   2.0.0
 */
class M2MException extends RuntimeException
{
}
