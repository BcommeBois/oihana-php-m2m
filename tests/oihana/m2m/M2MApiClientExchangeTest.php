<?php

namespace tests\oihana\m2m;

use InvalidArgumentException;
use LogicException;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

use oihana\m2m\M2MApiClient;
use oihana\m2m\exceptions\ApiResponseException;
use oihana\m2m\exceptions\IdentityProviderUnavailableException;
use oihana\m2m\exceptions\KeyfileInvalidException;
use oihana\m2m\exceptions\M2MException;
use oihana\m2m\schema\Keyfile;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\RequestInterface;

/**
 * Tests for the critical path of the M2M client : the signed assertion, the
 * token exchange and its cache, the retry on a stale token, the exceptions,
 * the request paths and the secrets.
 *
 * No network : every answer comes from a Guzzle `MockHandler`, and the RSA key
 * pair is generated for the test run.
 */
#[CoversClass( M2MApiClient::class )]
class M2MApiClientExchangeTest extends TestCase
{
    private const string API = 'https://api.example.com' ;

    private const string IDP = 'https://idp.example.com' ;

    private static string $privateKey = '' ;

    private static string $publicKey = '' ;

    /**
     * The requests sent, with their options, as recorded by {@see self::recorder()}.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $history = [] ;

    public static function setUpBeforeClass() :void
    {
        $pair = openssl_pkey_new([ 'private_key_bits' => 2048 , 'private_key_type' => OPENSSL_KEYTYPE_RSA ]) ;

        self::assertNotFalse( $pair ) ;

        openssl_pkey_export( $pair , $private ) ;

        $details = openssl_pkey_get_details( $pair ) ;

        self::assertIsArray( $details ) ;
        self::assertIsString( $private ) ;
        self::assertIsString( $details[ 'key' ] ) ;

        self::$privateKey = $private ;
        self::$publicKey  = $details[ 'key' ] ;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function pathsLeavingTheHost() :array
    {
        return
        [
            'no leading slash'   => [ '@other.example/steal' ] ,
            'network path'       => [ '//other.example/steal' ] ,
            'absolute url'       => [ 'https://other.example/steal' ] ,
            'empty path'         => [ '' ] ,
            'backslash'          => [ '/\\other.example' ] ,
        ] ;
    }

    public function testAssertionIsSignedForTheIdentityProvider() :void
    {
        $client = $this->client( [ $this->token() ] ) ;

        $client->getToken() ;

        parse_str( (string) $this->request( 0 )->getBody() , $form ) ;

        $this->assertSame( 'urn:ietf:params:oauth:grant-type:jwt-bearer' , $form[ 'grant_type' ] ?? null ) ;
        $this->assertSame( 'openid' , $form[ 'scope' ] ?? null ) ;

        $assertion = $form[ 'assertion' ] ?? '' ;
        $this->assertIsString( $assertion ) ;

        $claims = (array) JWT::decode( $assertion , new Key( self::$publicKey , 'RS256' ) ) ;
        $header = json_decode( base64_decode( strtr( explode( '.' , $assertion )[ 0 ] , '-_' , '+/' ) ) , true ) ;

        $this->assertIsArray( $header ) ;
        $this->assertIsInt( $claims[ 'iat' ] ) ;
        $this->assertIsInt( $claims[ 'exp' ] ) ;
        $this->assertSame( 'kid-1'      , $header[ 'kid' ] ?? null ) ;
        $this->assertSame( 'user-123'   , $claims[ 'iss' ] ) ;
        $this->assertSame( 'user-123'   , $claims[ 'sub' ] ) ;
        $this->assertSame( self::IDP    , $claims[ 'aud' ] ) ;
        $this->assertSame( M2MApiClient::ASSERTION_TTL_SECONDS + M2MApiClient::CLOCK_SKEW_SECONDS , $claims[ 'exp' ] - $claims[ 'iat' ] ) ;
        $this->assertLessThan( time() , $claims[ 'iat' ] ) ;
    }

    public function testTokenEndpointFollowsNoRedirection() :void
    {
        $this->client( [ $this->token() ] )->getToken() ;

        $options = $this->history[ 0 ][ 'options' ] ?? null ;

        $this->assertIsArray( $options ) ;
        $this->assertSame( self::IDP . '/oauth/v2/token' , (string) $this->request( 0 )->getUri() ) ;
        $this->assertFalse( $options[ 'allow_redirects' ] ?? null ) ;
    }

    public function testTokenIsCachedAcrossCalls() :void
    {
        $client = $this->client( [ $this->token() , $this->json( [ 'result' => 1 ] ) , $this->json( [ 'result' => 2 ] ) ] ) ;

        $client->get( '/products' ) ;
        $second = $client->get( '/products' ) ;

        $this->assertSame( [ 'result' => 2 ] , $second ) ;
        $this->assertCount( 3 , $this->history ) ;
        $this->assertSame( 'Bearer token-1' , $this->request( 2 )->getHeaderLine( 'Authorization' ) ) ;
    }

    public function testTokenCloseToItsExpirationIsRenewed() :void
    {
        $client = $this->client( [ $this->token( 'token-1' , 30 ) , $this->token( 'token-2' ) ] ) ;

        $this->assertSame( 'token-1' , $client->getToken() ) ;
        $this->assertSame( 'token-2' , $client->getToken() ) ;
    }

    public function testStaleTokenIsRetriedOnceWithAFreshOne() :void
    {
        $client = $this->client
        ([
            $this->token( 'token-1' ) ,
            $this->json( [ 'reason' => 'session_expired' ] , 401 ) ,
            $this->token( 'token-2' ) ,
            $this->json( [ 'result' => 'ok' ] ) ,
        ]) ;

        $this->assertSame( [ 'result' => 'ok' ] , $client->get( '/products' ) ) ;
        $this->assertSame( 'Bearer token-2' , $this->request( 3 )->getHeaderLine( 'Authorization' ) ) ;
    }

    public function testTwoStaleTokensMeanTheKeyfileIsRefused() :void
    {
        $client = $this->client
        ([
            $this->token( 'token-1' ) ,
            $this->json( [] , 401 ) ,
            $this->token( 'token-2' ) ,
            $this->json( [] , 401 ) ,
        ]) ;

        try
        {
            $client->get( '/products' ) ;
            $this->fail( 'A KeyfileInvalidException was expected.' ) ;
        }
        catch( KeyfileInvalidException $e )
        {
            $this->assertInstanceOf( ApiResponseException::class , $e->getPrevious() ) ;
        }
    }

    public function testFinalUnauthorizedReasonIsNotRetried() :void
    {
        $client = $this->client
        ([
            $this->token() ,
            $this->json( [ 'reason' => 'service_inactive' , 'details' => 'Service "widgets" is inactive' ] , 401 ) ,
        ]) ;

        try
        {
            $client->get( '/products' ) ;
            $this->fail( 'An ApiResponseException was expected.' ) ;
        }
        catch( ApiResponseException $e )
        {
            $this->assertSame( 401 , $e->getStatusCode() ) ;
            $this->assertSame( 'service_inactive' , $e->getReason() ) ;
            $this->assertSame( 'Service "widgets" is inactive' , $e->getDetails() ) ;
            $this->assertFalse( $e->isRetryable() ) ;
            $this->assertCount( 2 , $this->history , 'no second exchange' ) ;
        }
    }

    public function testForbiddenAnswerIsAnApiResponseException() :void
    {
        $client = $this->client( [ $this->token() , $this->json( [ 'reason' => 'service_ip_not_allowed' ] , 403 ) ] ) ;

        try
        {
            $client->get( '/products' ) ;
            $this->fail( 'An ApiResponseException was expected.' ) ;
        }
        catch( ApiResponseException $e )
        {
            $this->assertSame( 403 , $e->getStatusCode() ) ;
            $this->assertSame( 'service_ip_not_allowed' , $e->getReason() ) ;
        }
    }

    public function testUnavailableApiCarriesItsRetryDelay() :void
    {
        $client = $this->client
        ([
            $this->token() ,
            new Response( 503 , [ 'Content-Type' => 'application/json' , 'Retry-After' => '5' ] , (string) json_encode( [ 'reason' => 'authentication_unavailable' ] ) ) ,
        ]) ;

        try
        {
            $client->get( '/products' ) ;
            $this->fail( 'An ApiResponseException was expected.' ) ;
        }
        catch( ApiResponseException $e )
        {
            $this->assertSame( 503 , $e->getStatusCode() ) ;
            $this->assertSame( 5 , $e->getRetryAfter() ) ;
            $this->assertTrue( $e->isRetryable() ) ;
        }
    }

    public function testHtmlErrorPageIsAnApiResponseExceptionWithoutReason() :void
    {
        $client = $this->client( [ $this->token() , new Response( 502 , [ 'Content-Type' => 'text/html' ] , '<html>Bad Gateway</html>' ) ] ) ;

        try
        {
            $client->get( '/products' ) ;
            $this->fail( 'An ApiResponseException was expected.' ) ;
        }
        catch( ApiResponseException $e )
        {
            $this->assertSame( 502 , $e->getStatusCode() ) ;
            $this->assertNull( $e->getReason() ) ;
            $this->assertSame( '<html>Bad Gateway</html>' , $e->getBody() ) ;
        }
    }

    public function testEmptySuccessfulAnswerIsAnEmptyArray() :void
    {
        $this->assertSame( [] , $this->client( [ $this->token() , new Response( 204 ) ] )->delete( '/widgets/1' ) ) ;
    }

    public function testRequestBodyIsSentAsJson() :void
    {
        $this->client( [ $this->token() , $this->json( [ 'result' => 'ok' ] , 201 ) ] )->post( '/widgets' , [ 'name' => 'Model A widget' ] ) ;

        $request = $this->request( 1 ) ;

        $this->assertSame( 'POST' , $request->getMethod() ) ;
        $this->assertSame( self::API . '/widgets' , (string) $request->getUri() ) ;
        $this->assertSame( '{"name":"Model A widget"}' , (string) $request->getBody() ) ;
    }

    public function testRefusedAssertionIsAnInvalidKeyfile() :void
    {
        $this->expectException( KeyfileInvalidException::class ) ;

        $this->client( [ $this->json( [ 'error' => 'invalid_grant' ] , 400 ) ] )->getToken() ;
    }

    /**
     * @return array<string, array{0: Response|ConnectException}>
     */
    public static function unavailableIdentityProviders() :array
    {
        return
        [
            'server error'      => [ new Response( 500 ) ] ,
            'bad gateway'       => [ new Response( 502 ) ] ,
            'too many requests' => [ new Response( 429 , [ 'Retry-After' => '30' ] ) ] ,
            'redirection'       => [ new Response( 302 , [ 'Location' => 'https://other.example/token' ] ) ] ,
            'no access token'   => [ new Response( 200 , [] , '{"token_type":"Bearer"}' ) ] ,
            'not json'          => [ new Response( 200 , [] , '<html>maintenance</html>' ) ] ,
            'unreachable'       => [ new ConnectException( 'Connection refused' , new Request( 'POST' , self::IDP . '/oauth/v2/token' ) ) ] ,
        ] ;
    }

    #[DataProvider( 'unavailableIdentityProviders' )]
    public function testIdentityProviderThatCannotAnswerIsUnavailable( Response|ConnectException $answer ) :void
    {
        $this->expectException( IdentityProviderUnavailableException::class ) ;

        $this->client( [ $answer ] )->getToken() ;
    }

    public function testRateLimitedIdentityProviderGivesItsDelay() :void
    {
        try
        {
            $this->client( [ new Response( 429 , [ 'Retry-After' => '30' ] ) ] )->getToken() ;
            $this->fail( 'An IdentityProviderUnavailableException was expected.' ) ;
        }
        catch( IdentityProviderUnavailableException $e )
        {
            $this->assertSame( 429 , $e->getStatusCode() ) ;
            $this->assertSame( 30  , $e->getRetryAfter() ) ;
        }
    }

    public function testUnusablePrivateKeyIsAnInvalidKeyfile() :void
    {
        $client = new M2MApiClient
        (
            [ Keyfile::USER_ID => 'user-123' , Keyfile::KEY => 'not a key' , Keyfile::KEY_ID => 'kid-1' ] ,
            self::IDP ,
            self::API ,
            $this->http( [] )
        ) ;

        $this->expectException( KeyfileInvalidException::class ) ;

        $client->getToken() ;
    }

    public function testEveryExceptionSharesOneRoot() :void
    {
        $this->assertInstanceOf( M2MException::class , new KeyfileInvalidException( 'x' ) ) ;
        $this->assertInstanceOf( M2MException::class , new IdentityProviderUnavailableException( 'x' ) ) ;
        $this->assertInstanceOf( M2MException::class , new ApiResponseException( 500 ) ) ;
    }

    #[DataProvider( 'pathsLeavingTheHost' )]
    public function testPathThatCouldLeaveTheHostIsRefusedBeforeAnyRequest( string $path ) :void
    {
        $client = $this->client( [ $this->token() ] ) ;

        try
        {
            $client->get( $path ) ;
            $this->fail( 'An InvalidArgumentException was expected.' ) ;
        }
        catch( InvalidArgumentException )
        {
            $this->assertCount( 0 , $this->history , 'nothing was sent, not even the token exchange' ) ;
        }
    }

    public function testHttpErrorsAreOffWhateverTheInjectedClient() :void
    {
        $this->history = [] ;

        $stack = HandlerStack::create( new MockHandler( [ $this->token() , $this->json( [ 'reason' => 'forbidden' ] , 403 ) ] ) ) ;
        $stack->push( $this->recorder() ) ;

        $client = new M2MApiClient( $this->keyfile() , http : new Client( [ 'handler' => $stack , 'http_errors' => true ] ) ) ;

        $this->expectException( ApiResponseException::class ) ;

        $client->get( '/products' ) ;
    }

    public function testHttpUrlsAreRefusedByDefault() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new M2MApiClient( $this->keyfile() , apiBaseUrl : 'http://api.example.com' ) ;
    }

    public function testHttpUrlsAreAcceptedWhenInsecureIsAllowed() :void
    {
        $client = new M2MApiClient( $this->keyfile() , issuer : 'http://localhost:8080' , apiBaseUrl : 'http://localhost:8000' , allowInsecure : true ) ;

        $this->assertInstanceOf( M2MApiClient::class , $client ) ;
    }

    public function testRelativeBaseUrlIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new M2MApiClient( $this->keyfile() , issuer : 'idp.example.com' ) ;
    }

    public function testDebugOutputHidesTheKeyAndTheToken() :void
    {
        $client = $this->client( [ $this->token( 'secret-token' ) ] ) ;
        $client->getToken() ;

        $dump = print_r( $client , true ) ;

        $this->assertStringNotContainsString( 'PRIVATE KEY'  , $dump ) ;
        $this->assertStringNotContainsString( 'secret-token' , $dump ) ;
        $this->assertStringContainsString( M2MApiClient::MASK , $dump ) ;
        $this->assertStringContainsString( self::API , $dump ) ;
    }

    public function testClientCannotBeSerialized() :void
    {
        $this->expectException( LogicException::class ) ;

        serialize( $this->client( [] ) ) ;
    }

    /**
     * Builds a client whose HTTP layer answers the given queue, and records
     * every request in {@see self::$history}.
     *
     * @param list<Response|ConnectException> $queue
     */
    private function client( array $queue ) :M2MApiClient
    {
        return new M2MApiClient( $this->keyfile() , http : $this->http( $queue ) ) ;
    }

    /**
     * @param list<Response|ConnectException> $queue
     */
    private function http( array $queue ) :Client
    {
        $this->history = [] ;

        $stack = HandlerStack::create( new MockHandler( $queue ) ) ;
        $stack->push( $this->recorder() ) ;

        return new Client( [ 'handler' => $stack ] ) ;
    }

    /**
     * @param array<mixed> $body
     */
    private function json( array $body , int $status = 200 ) :Response
    {
        return new Response( $status , [ 'Content-Type' => 'application/json' ] , (string) json_encode( $body ) ) ;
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

    /**
     * A Guzzle middleware that records every request with its options in {@see self::$history}.
     */
    private function recorder() :callable
    {
        return function( callable $handler ) :callable
        {
            return function( RequestInterface $request , array $options ) use ( $handler ) :mixed
            {
                $this->history[] = [ 'request' => $request , 'options' => $options ] ;

                return $handler( $request , $options ) ;
            } ;
        } ;
    }

    /**
     * Returns the request recorded at the given position.
     */
    private function request( int $index ) :RequestInterface
    {
        $request = $this->history[ $index ][ 'request' ] ?? null ;

        $this->assertInstanceOf( RequestInterface::class , $request ) ;

        return $request ;
    }

    private function token( string $token = 'token-1' , int $expiresIn = 3600 ) :Response
    {
        return $this->json( [ 'access_token' => $token , 'token_type' => 'Bearer' , 'expires_in' => $expiresIn ] ) ;
    }
}
