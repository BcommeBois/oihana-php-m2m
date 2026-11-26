<?php

namespace tests\oihana\m2m;

use Throwable;

use oihana\m2m\M2MApiClient;

/**
 * An M2M client that keeps the errors of its shared cache, to check that they
 * reach the {@see M2MApiClient::onCacheFailure()} extension hook.
 */
class CacheFailureRecordingClient extends M2MApiClient
{
    /**
     * The errors received by {@see self::onCacheFailure()}, in order.
     *
     * @var array<int, Throwable>
     */
    public array $cacheFailures = [] ;

    protected function onCacheFailure( Throwable $error ) :void
    {
        $this->cacheFailures[] = $error ;
    }
}
