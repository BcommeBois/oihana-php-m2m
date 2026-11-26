<?php

namespace tests\oihana\m2m;

use DateInterval;
use RuntimeException;

use Psr\SimpleCache\CacheInterface;

/**
 * An in-memory PSR-16 cache for the tests : it keeps the entries and the
 * lifetime asked for each one, counts the deletions, and can be switched to a
 * failing mode where every method throws.
 */
class ArrayCache implements CacheInterface
{
    /**
     * Creates the cache.
     *
     * @param bool $failing When `true`, every method throws a `RuntimeException`.
     */
    public function __construct( public bool $failing = false )
    {
    }

    /**
     * The keys passed to {@see self::delete()}, in order.
     *
     * @var array<int, string>
     */
    public array $deleted = [] ;

    /**
     * The entries, by key.
     *
     * @var array<string, mixed>
     */
    public array $items = [] ;

    /**
     * The lifetime asked for each entry, by key.
     *
     * @var array<string, null|int|DateInterval>
     */
    public array $ttls = [] ;

    public function clear() :bool
    {
        $this->fail() ;
        $this->items = [] ;
        $this->ttls  = [] ;
        return true ;
    }

    public function delete( string $key ) :bool
    {
        $this->fail() ;
        $this->deleted[] = $key ;
        unset( $this->items[ $key ] , $this->ttls[ $key ] ) ;
        return true ;
    }

    /**
     * @param iterable<string> $keys
     */
    public function deleteMultiple( iterable $keys ) :bool
    {
        foreach( $keys as $key )
        {
            $this->delete( $key ) ;
        }
        return true ;
    }

    public function get( string $key , mixed $default = null ) :mixed
    {
        $this->fail() ;
        return array_key_exists( $key , $this->items ) ? $this->items[ $key ] : $default ;
    }

    /**
     * @param iterable<string> $keys
     *
     * @return array<string, mixed>
     */
    public function getMultiple( iterable $keys , mixed $default = null ) :iterable
    {
        $values = [] ;

        foreach( $keys as $key )
        {
            $values[ $key ] = $this->get( $key , $default ) ;
        }

        return $values ;
    }

    public function has( string $key ) :bool
    {
        $this->fail() ;
        return array_key_exists( $key , $this->items ) ;
    }

    public function set( string $key , mixed $value , null|int|DateInterval $ttl = null ) :bool
    {
        $this->fail() ;
        $this->items[ $key ] = $value ;
        $this->ttls[ $key ]  = $ttl ;
        return true ;
    }

    /**
     * @param iterable<string, mixed> $values
     */
    public function setMultiple( iterable $values , null|int|DateInterval $ttl = null ) :bool
    {
        foreach( $values as $key => $value )
        {
            $this->set( $key , $value , $ttl ) ;
        }
        return true ;
    }

    /**
     * Throws when the cache is in its failing mode.
     *
     * @throws RuntimeException When {@see self::$failing} is `true`.
     */
    private function fail() :void
    {
        if( $this->failing )
        {
            throw new RuntimeException( 'The cache is down.' ) ;
        }
    }
}
