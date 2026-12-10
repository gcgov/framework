<?php

declare(strict_types=1);

namespace gcgov\framework\tests\Unit;

use gcgov\framework\exceptions\routeException;
use gcgov\framework\models\route;
use gcgov\framework\router;
use gcgov\framework\services\log;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A CLI route is registered under the method "CLI" and is never authenticated. The
 * dispatcher used to match it on $_SERVER['REQUEST_METHOD'] alone, and over HTTP the client
 * chooses that value: nginx forwards any method token to PHP-FPM. `curl -X CLI /cli/...`
 * therefore ran the route with no token.
 *
 * The SAPI now decides. Under anything except the PHP CLI the CLI routes never reach the
 * dispatcher, so no spelling of the method can match one.
 *
 * The route() tests run against the \app\router stub of tests/bootstrap.php:
 *   GET        /widget
 *   CLI        /cli/cleanup
 *   GET + CLI  /cli/report
 */
#[CoversClass(router::class)]
final class CliRouteSapiTest extends TestCase {

	/** @var array<string, mixed> */
	private array $originalServer = [];

	/** @var array<string, \Monolog\Logger> */
	private array $originalLoggers = [];


	protected function setUp(): void {
		$this->originalServer  = $_SERVER;
		$this->originalLoggers = ( new \ReflectionProperty( log::class, 'loggers' ) )->getValue();
	}


	protected function tearDown(): void {
		$_SERVER = $this->originalServer;
		( new \ReflectionProperty( log::class, 'loggers' ) )->setValue( null, $this->originalLoggers );
	}


	/** @return array<string, array{string}> */
	public static function webSapis(): array {
		return [
			'php-fpm'           => [ 'fpm-fcgi' ],
			'php-cgi'           => [ 'cgi-fcgi' ],
			'apache mod_php'    => [ 'apache2handler' ],
			'php -S'            => [ 'cli-server' ],
			'litespeed'         => [ 'litespeed' ],
			'an unknown SAPI'   => [ 'something-new' ],
			'no SAPI name'      => [ '' ],
			'not exactly "cli"' => [ 'CLI' ],
		];
	}


	public function testTheCliSapiKeepsEveryRoute(): void {
		$routes = $this->routes();

		self::assertSame( $routes, router::routesForSapi( $routes, 'cli' ) );
	}


	#[DataProvider('webSapis')]
	public function testAnyOtherSapiDropsTheCliRoutes( string $sapi ): void {
		$kept = router::routesForSapi( $this->routes(), $sapi );

		self::assertSame( [ '/widget', '/cli/report' ], array_map( static fn( route $route ) => $route->route, $kept ) );
	}


	/** A route registered for both keeps its HTTP methods and loses only "CLI". */
	public function testAMixedRouteKeepsItsHttpMethods(): void {
		$mixed = new route( [ 'GET', 'CLI', 'POST' ], '/cli/report', '\app\controllers\cli\report', 'run', true, [ 'Report.Read' ], true, 'Run the report' );

		$kept = router::routesForSapi( [ $mixed ], 'fpm-fcgi' );

		self::assertCount( 1, $kept );
		self::assertSame( [ 'GET', 'POST' ], $kept[ 0 ]->httpMethod );
		self::assertSame( '/cli/report', $kept[ 0 ]->route );
		self::assertSame( '\app\controllers\cli\report', $kept[ 0 ]->class );
		self::assertSame( 'run', $kept[ 0 ]->method );
		self::assertTrue( $kept[ 0 ]->authentication );
		self::assertSame( [ 'Report.Read' ], $kept[ 0 ]->requiredRoles );
		self::assertTrue( $kept[ 0 ]->allowShortLivedUrlTokens );
		self::assertSame( 'Run the report', $kept[ 0 ]->description );
	}


	/** The route table of \app\router is the application's own object: it is not edited. */
	public function testTheOriginalRouteIsNotModified(): void {
		$mixed = new route( [ 'GET', 'CLI' ], '/cli/report', '\app\controllers\cli\report', 'run' );

		router::routesForSapi( [ $mixed ], 'fpm-fcgi' );

		self::assertSame( [ 'GET', 'CLI' ], $mixed->httpMethod );
	}


	/**
	 * FastRoute compares the method verbatim, so a route registered as "cli" answers a
	 * request that names "cli". The rule must not depend on the spelling.
	 */
	#[DataProvider('cliSpellings')]
	public function testTheMethodSpellingDoesNotDefeatTheRule( string|array $httpMethod ): void {
		$kept = router::routesForSapi( [ new route( $httpMethod, '/cli/cleanup', '\app\controllers\cli\maintenance', 'cleanup' ) ], 'fpm-fcgi' );

		self::assertSame( [], $kept );
	}


	/** @return array<string, array{string|string[]}> */
	public static function cliSpellings(): array {
		return [
			'upper case'       => [ 'CLI' ],
			'lower case'       => [ 'cli' ],
			'mixed case'       => [ 'Cli' ],
			'array'            => [ [ 'CLI' ] ],
			'array, both ways' => [ [ 'cli', 'CLI' ] ],
		];
	}


	/** The regression: the request that ran a CLI route over HTTP with no token. */
	#[DataProvider('webSapis')]
	public function testACliRouteIsNotFoundUnderAWebSapi( string $sapi ): void {
		$log = $this->captureLog( 'Framework Lifecycle' );
		$this->request( 'CLI', '/cli/cleanup' );

		try {
			( new router( [] ) )->route( $sapi );
			self::fail( 'a CLI route must not be dispatched under the "' . $sapi . '" SAPI' );
		}
		catch( routeException $e ) {
			// The same answer as a path that does not exist.
			self::assertSame( 404, $e->getCode() );
		}

		self::assertTrue( $log->hasWarningThatContains( 'refused a request that names the method "CLI"' ), 'the refusal is a security event and must be visible in the log' );
	}


	#[DataProvider('cliSpellings')]
	public function testNoSpellingOfTheMethodReachesACliRoute( string|array $httpMethod ): void {
		$this->captureLog( 'Framework Lifecycle' );
		$this->request( is_array( $httpMethod ) ? $httpMethod[ 0 ] : $httpMethod, '/cli/cleanup' );

		$this->expectException( routeException::class );
		$this->expectExceptionCode( 404 );

		( new router( [] ) )->route( 'fpm-fcgi' );
	}


	/** A mixed route answers GET over HTTP, and refuses "CLI" with 405. */
	public function testAMixedRouteAnswersItsHttpMethodUnderAWebSapi(): void {
		$this->request( 'GET', '/cli/report' );

		$routeHandler = ( new router( [] ) )->route( 'fpm-fcgi' );

		self::assertSame( '\app\controllers\cli\report', $routeHandler->class );
		self::assertSame( 'run', $routeHandler->method );
	}


	public function testAMixedRouteRefusesTheCliMethodUnderAWebSapi(): void {
		$this->captureLog( 'Framework Lifecycle' );
		$this->request( 'CLI', '/cli/report' );

		$this->expectException( routeException::class );
		$this->expectExceptionCode( 405 );

		( new router( [] ) )->route( 'fpm-fcgi' );
	}


	/** `gf cli` and the legacy app/cli/index.php entry must keep working. */
	public function testACliRouteIsDispatchedUnderTheCliSapi(): void {
		$log = $this->captureLog( 'Framework Lifecycle' );
		$this->request( 'CLI', '/cli/cleanup' );

		$routeHandler = ( new router( [] ) )->route( 'cli' );

		self::assertSame( '\app\controllers\cli\maintenance', $routeHandler->class );
		self::assertSame( 'cleanup', $routeHandler->method );
		self::assertFalse( $log->hasWarningRecords() );
	}


	/**
	 * The default argument is the engine's own constant, fully qualified. An unqualified
	 * PHP_SAPI resolves to gcgov\framework\PHP_SAPI first, which any code can define().
	 */
	public function testTheDefaultSapiIsTheEngineConstant(): void {
		$parameter = ( new \ReflectionMethod( router::class, 'route' ) )->getParameters()[ 0 ];

		self::assertSame( \PHP_SAPI, $parameter->getDefaultValue() );
		self::assertSame( 'PHP_SAPI', $parameter->getDefaultValueConstantName() );
	}


	/** framework::runApp() must not pass a SAPI: the constant is the only trusted source. */
	public function testRunAppDoesNotChooseTheSapi(): void {
		$source = (string)file_get_contents( __DIR__ . '/../../src/framework.php' );

		self::assertStringContainsString( '$router->route();', $source );
	}


	/** An ordinary HTTP request is not affected, and is not logged as a refusal. */
	public function testAnHttpRouteIsUnaffected(): void {
		$log = $this->captureLog( 'Framework Lifecycle' );
		$this->request( 'GET', '/widget' );

		$routeHandler = ( new router( [] ) )->route( 'fpm-fcgi' );

		self::assertSame( '\app\controllers\widget', $routeHandler->class );
		self::assertFalse( $log->hasWarningRecords() );
	}


	/**
	 * Route one channel's records into a TestHandler for the rest of this test. The log
	 * service writes to a file under the application root otherwise.
	 */
	private function captureLog( string $channel ): TestHandler {
		$loggers = new \ReflectionProperty( log::class, 'loggers' );
		/** @var array<string, \Monolog\Logger> $current */
		$current = $loggers->getValue();

		$handler             = new TestHandler();
		$current[ $channel ] = new Logger( $channel, [ $handler ] );
		$loggers->setValue( null, $current );

		return $handler;
	}


	private function request( string $method, string $uri ): void {
		$_SERVER[ 'REQUEST_METHOD' ] = $method;
		$_SERVER[ 'REQUEST_URI' ]    = $uri;
	}


	/** @return route[] */
	private function routes(): array {
		return [
			new route( 'GET', '/widget', '\app\controllers\widget', 'getAll' ),
			new route( 'CLI', '/cli/cleanup', '\app\controllers\cli\maintenance', 'cleanup' ),
			new route( [ 'GET', 'CLI' ], '/cli/report', '\app\controllers\cli\report', 'run' ),
		];
	}

}
