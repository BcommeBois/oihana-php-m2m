<?php

namespace tests\oihana\m2m;

use RuntimeException;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

use oihana\m2m\M2MApiClient;
use oihana\m2m\exceptions\ApiResponseException;
use oihana\m2m\schema\CachedTokenField;
use oihana\m2m\schema\Keyfile;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\RequestInterface;

/**
 * Tests for the shared cache of the access token (PSR-16) : what is written,
 * what is read back, what is ignored, the deletion on a stale token, and a
 * failing cache that never fails a call.
 *
 * No network : every answer comes from a Guzzle `MockHandler`, and the RSA key
 * pair is generated for the test run.
 */
#[CoversClass( M2MApiClient::class )]
class M2MApiClientCacheTest extends TestCase
{
    private const string API = 'https://api.example.com' ;

    private const string IDP = 'https://idp.example.com' ;

    private static string $privateKey = '' ;

    /**
     * The requests sent by the last client built, in order.
     *
     * @var array<int, RequestInterface>
     */
    private array $sent = [] ;

    public static function setUpBeforeClass() :void
    {
        $pair = openssl_pkey_new([ 'private_key_bits' => 2048 , 'private_key_type' => OPENSSL_KEYTYPE_RSA ]) ;

        self::assertNotFalse( $pair ) ;

        openssl_pkey_export( $pair , $private ) ;

        self::assertIsString( $private ) ;

        self::$privateKey = $private ;
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unreadableEntries() :array
    {
        $later = time() + 3600 ;

        return
        [
            'not an array'       => [ 'token-0' ] ,
            'empty token'        => [ [ CachedTokenField::TOKEN => ''      , CachedTokenField::EXPIRES_AT => $later ] ] ,
            'token not a string' => [ [ CachedTokenField::TOKEN => 42      , CachedTokenField::EXPIRES_AT => $later ] ] ,
            'no expiration'      => [ [ CachedTokenField::TOKEN => 'token-0' ] ] ,
            'expiration string'  => [ [ CachedTokenField::TOKEN => 'token-0' , CachedTokenField::EXPIRES_AT => (string) $later ] ] ,
            'already expired'    => [ [ CachedTokenField::TOKEN => 'token-0' , CachedTokenField::EXPIRES_AT => time() - 10 ] ] ,
        ] ;
    }

    public function testWithoutCacheEveryClientExchanges() :void
    {
        $this->client( [ $this->token( 'token-1' ) ] )->getToken() ;

        $this->assertSame( 'token-2' , $this->client( [ $this->token( 'token-2' ) ] )->getToken() ) ;
        $this->assertCount( 1 , $this->sent ) ;
    }

    public function testExchangedTokenIsWrittenWithItsLifetime() :void
    {
        $cache = new ArrayCache() ;

        $this->client( [ $this->token( 'token-1' , 3600 ) ] , $cache )->getToken() ;

        $this->assertCount( 1 , $cache->items ) ;

        $key   = array_key_first( $cache->items ) ;
        $entry = $cache->items[ $key ] ;
        $ttl   = $cache->ttls[ $key ] ;

        $this->assertIsArray( $entry ) ;
        $this->assertIsInt( $ttl ) ;
        $this->assertIsInt( $entry[ CachedTokenField::EXPIRES_AT ] ?? null ) ;
        $this->assertSame( 'token-1' , $entry[ CachedTokenField::TOKEN ] ?? null ) ;
        $this->assertEqualsWithDelta( time() + 3600 , $entry[ CachedTokenField::EXPIRES_AT ] , 2 ) ;
        $this->assertEqualsWithDelta( 3600 - M2MApiClient::REFRESH_SAFETY_MARGIN , $ttl , 2 ) ;
    }

    public function testTokenOfTheCacheSkipsTheExchange() :void
    {
        $cache = new ArrayCache() ;

        $this->client( [ $this->token( 'token-1' ) ] , $cache )->getToken() ;

        $result = $this->client( [ $this->json( [ 'result' => 'ok' ] ) ] , $cache )->get( '/products' ) ;

        $this->assertSame( [ 'result' => 'ok' ] , $result ) ;
        $this->assertCount( 1 , $this->sent ) ;
        $this->assertSame( self::API . '/products' , (string) $this->sent[ 0 ]->getUri() ) ;
        $this->assertSame( 'Bearer token-1' , $this->sent[ 0 ]->getHeaderLine( 'Authorization' ) ) ;
    }

    public function testEntryAboutToExpireIsIgnored() :void
    {
        $cache = new ArrayCache() ;
        $key   = $this->keyOf() ;

        $cache->items[ $key ] = [ CachedTokenField::TOKEN => 'token-0' , CachedTokenField::EXPIRES_AT => time() + 30 ] ;

        $this->assertSame( 'token-2' , $this->client( [ $this->token( 'token-2' ) ] , $cache )->getToken() ) ;
        $this->assertSame( 'token-2' , $this->entry( $cache , $key )[ CachedTokenField::TOKEN ] ?? null ) ;
    }

    #[DataProvider( 'unreadableEntries' )]
    public function testUnreadableEntryIsIgnored( mixed $entry ) :void
    {
        $cache = new ArrayCache() ;
        $key   = $this->keyOf() ;

        $cache->items[ $key ] = $entry ;

        $this->assertSame( 'token-2' , $this->client( [ $this->token( 'token-2' ) ] , $cache )->getToken() ) ;
        $this->assertSame( 'token-2' , $this->entry( $cache , $key )[ CachedTokenField::TOKEN ] ?? null ) ;
    }

    public function testShortLivedTokenIsNotWritten() :void
    {
        $cache = new ArrayCache() ;

        $this->client( [ $this->token( 'token-1' , M2MApiClient::REFRESH_SAFETY_MARGIN ) ] , $cache )->getToken() ;

        $this->assertSame( [] , $cache->items ) ;
    }

    public function testTwoIdentitiesOrTwoScopesUseTwoKeys() :void
    {
        $cache = new ArrayCache() ;

        $this->client( [ $this->token( 'token-1' ) ] , $cache )->getToken() ;
        $this->client( [ $this->token( 'token-2' ) ] , $cache , [ Keyfile::USER_ID => 'user-456' ] )->getToken() ;
        $this->client( [ $this->token( 'token-3' ) ] , $cache , [ Keyfile::SCOPE => 'openid profile' ] )->getToken() ;

        $this->assertCount( 3 , $cache->items ) ;

        foreach( array_keys( $cache->items ) as $key )
        {
            $this->assertMatchesRegularExpression( '/^oihana\.m2m\.[0-9a-f]{32}$/' , $key ) ;
            $this->assertLessThanOrEqual( 64 , strlen( $key ) ) ;
        }
    }

    public function testStaleTokenIsForgottenAndReplaced() :void
    {
        $cache  = new ArrayCache() ;
        $client = $this->client
        ([
            $this->token( 'token-1' ) ,
            $this->json( [ 'reason' => 'session_expired' ] , 401 ) ,
            $this->token( 'token-2' ) ,
            $this->json( [ 'result' => 'ok' ] ) ,
        ] , $cache ) ;

        $this->assertSame( [ 'result' => 'ok' ] , $client->get( '/products' ) ) ;

        $key = $this->keyOf() ;

        $this->assertSame( [ $key ] , $cache->deleted ) ;
        $this->assertSame( 'token-2' , $this->entry( $cache , $key )[ CachedTokenField::TOKEN ] ?? null ) ;
    }

    public function testFinalRefusalLeavesTheCacheUntouched() :void
    {
        $cache  = new ArrayCache() ;
        $client = $this->client
        ([
            $this->token( 'token-1' ) ,
            $this->json( [ 'reason' => 'service_inactive' ] , 401 ) ,
        ] , $cache ) ;

        try
        {
            $client->get( '/products' ) ;
            $this->fail( 'An ApiResponseException was expected.' ) ;
        }
        catch( ApiResponseException $e )
        {
            $this->assertSame( 'service_inactive' , $e->getReason() ) ;
        }

        $this->assertSame( [] , $cache->deleted ) ;
        $this->assertSame( 'token-1' , $this->entry( $cache , $this->keyOf() )[ CachedTokenField::TOKEN ] ?? null ) ;
    }

    public function testFailingCacheNeverFailsACall() :void
    {
        $client = new CacheFailureRecordingClient
        (
            $this->keyfile() ,
            http  : $this->http
            ([
                $this->token( 'token-1' ) ,
                $this->json( [] , 401 ) ,
                $this->token( 'token-2' ) ,
                $this->json( [ 'result' => 'ok' ] ) ,
            ]) ,
            cache : new ArrayCache( failing : true )
        ) ;

        $this->assertSame( [ 'result' => 'ok' ] , $client->get( '/products' ) ) ;

        // read + write, then on the stale token : delete + read + write.
        $this->assertCount( 5 , $client->cacheFailures ) ;
        $this->assertContainsOnlyInstancesOf( RuntimeException::class , $client->cacheFailures ) ;
    }

    public function testFactoryPassesTheCache() :void
    {
        $cache = new ArrayCache() ;
        $path  = (string) tempnam( sys_get_temp_dir() , 'm2m' ) ;

        try
        {
            file_put_contents( $path , (string) json_encode( $this->keyfile() ) ) ;

            M2MApiClient::fromKeyfile( $path , http : $this->http( [ $this->token( 'token-1' ) ] ) , cache : $cache )->getToken() ;
        }
        finally
        {
            unlink( $path ) ;
        }

        $this->assertCount( 1 , $cache->items ) ;
    }

    public function testDebugOutputShowsOnlyTheCacheClass() :void
    {
        $cache  = new ArrayCache() ;
        $client = $this->client( [ $this->token( 'token-1' ) ] , $cache ) ;

        $client->getToken() ;

        $output = print_r( $client , true ) ;

        $this->assertStringContainsString( ArrayCache::class , $output ) ;
        $this->assertStringNotContainsString( 'token-1' , $output ) ;
    }

    /**
     * @param array<int, Response>  $queue
     * @param array<string, string> $overrides Keyfile fields to replace.
     */
    private function client( array $queue , ?ArrayCache $cache = null , array $overrides = [] ) :M2MApiClient
    {
        return new M2MApiClient( array_replace( $this->keyfile() , $overrides ) , http : $this->http( $queue ) , cache : $cache ) ;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function entry( ArrayCache $cache , string $key ) :array
    {
        $entry = $cache->items[ $key ] ?? null ;

        $this->assertIsArray( $entry ) ;

        return $entry ;
    }

    /**
     * @param array<int, Response> $queue
     */
    private function http( array $queue ) :Client
    {
        $this->sent = [] ;

        $stack = HandlerStack::create( new MockHandler( $queue ) ) ;
        $stack->push( function( callable $handler ) :callable
        {
            return function( RequestInterface $request , array $options ) use ( $handler ) :mixed
            {
                $this->sent[] = $request ;

                return $handler( $request , $options ) ;
            } ;
        }) ;

        return new Client( [ 'handler' => $stack ] ) ;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function json( array $body , int $status = 200 ) :Response
    {
        return new Response( $status , [ 'Content-Type' => 'application/json' ] , (string) json_encode( $body ) ) ;
    }

    /**
     * Returns the cache key of the default keyfile, as the client writes it : a
     * first exchange on a scratch cache, whose only key is read back.
     */
    private function keyOf() :string
    {
        $scratch = new ArrayCache() ;

        new M2MApiClient( $this->keyfile() , http : new Client( [ 'handler' => HandlerStack::create( new MockHandler( [ $this->token() ] ) ) ] ) , cache : $scratch )->getToken() ;

        $key = array_key_first( $scratch->items ) ;

        $this->assertIsString( $key ) ;

        return $key ;
    }

    /**
     * @return array<string, string>
     */
    private function keyfile() :array
    {
        return
        [
            Keyfile::USER_ID      => 'user-123' ,
            Keyfile::KEY          => self::$privateKey ,
            Keyfile::KEY_ID       => 'kid-1' ,
            Keyfile::ISSUER       => self::IDP ,
            Keyfile::API_BASE_URL => self::API ,
        ] ;
    }

    private function token( string $token = 'token-1' , int $expiresIn = 3600 ) :Response
    {
        return $this->json( [ 'access_token' => $token , 'token_type' => 'Bearer' , 'expires_in' => $expiresIn ] ) ;
    }
}
