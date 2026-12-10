<?php
namespace gcgov\framework;


use gcgov\framework\exceptions\routeException;
use gcgov\framework\services\log;
use ReflectionClass;

final class router {

	/** The method a CLI route is registered under. It is not an HTTP method. */
	private const string CLI_METHOD = 'CLI';

	/** The only SAPI a CLI route is dispatched under: the PHP command line binary. */
	private const string CLI_SAPI = 'cli';

	private \gcgov\framework\interfaces\router $appRouter;

	/** @var \gcgov\framework\interfaces\router[] $serviceRouters  */
	private array $serviceRouters = [];

	/**
	 * @param string[] $serviceNamespaces
	 *
	 * @throws \gcgov\framework\exceptions\routeException
	 */
	public function __construct( array $serviceNamespaces ) {
		if(config::getEnvironmentConfig()->logging->lifecycle) {
			log::debug( 'Framework Lifecycle', '-Router- constructing framework\router' );
			log::debug( 'Framework Lifecycle', '-Router- check for routers in services' );
		}
		foreach($serviceNamespaces as $serviceNamespace) {
			try {
				$reflectionClassOfServiceRouter = new ReflectionClass( $serviceNamespace . '\router' );
				if(config::getEnvironmentConfig()->logging->lifecycle) {
					log::debug( 'Framework Lifecycle', '-Router- instantiate ' . $serviceNamespace . '\router' );
				}
				$serviceRouter = $reflectionClassOfServiceRouter->newInstance();
				if(!($serviceRouter instanceof \gcgov\framework\interfaces\router)) {
					error_log($serviceNamespace.'\router must implement \gcgov\framework\interfaces\router if it wants to be used as a router by gcgov\framework');
					continue;
				}
				$this->serviceRouters[] = $serviceRouter;
			}
			catch( \ReflectionException $e ) {
				//service does not have a router, no problem
			}
		}

		if(config::getEnvironmentConfig()->logging->lifecycle) {
			log::debug( 'Framework Lifecycle', '-Router- create \app\router' );
		}
		$this->appRouter = new \app\router();
	}


	/**
	 * @param  string  $sapi  The SAPI this process runs under. A caller never passes it:
	 *                        the parameter exists so a test can dispatch as a web SAPI.
	 *
	 * @return \gcgov\framework\models\routeHandler
	 * @throws \gcgov\framework\exceptions\routeException
	 */
	public function route( string $sapi = \PHP_SAPI ): \gcgov\framework\models\routeHandler {
		if(config::getEnvironmentConfig()->logging->lifecycle) {
			log::debug( 'Framework Lifecycle', '-Router- running framework\router route()' );
		}

		//get all routes
		$routes = $this->getRoutes();

		// A CLI route is never authenticated, so the SAPI is its only guard. Under a web
		// SAPI the CLI routes never reach the dispatcher: no request can match one.
		$routes = self::routesForSapi( $routes, $sapi );
		if( $sapi!==self::CLI_SAPI && strtoupper( $this->getHttpMethod() )===self::CLI_METHOD ) {
			log::warning( 'Framework Lifecycle', '-Router- refused a request that names the method "CLI" under the "' . $sapi . '" SAPI. A CLI route runs from the command line only: use `vendor/bin/gf cli <route>` with the php CLI binary.' );
		}

		//map routes to \FastRoute dispatcher
		$routeDispatcher = \FastRoute\simpleDispatcher( function( \FastRoute\RouteCollector $r ) use ( $routes ) {
			foreach( $routes as $route ) {
				$r->addRoute( $route->httpMethod, $route->route, new \gcgov\framework\models\routeHandler( $route->class, $route->method, $route->authentication, $route->requiredRoles, $route->allowShortLivedUrlTokens ) );
			}
		} );

		if(config::getEnvironmentConfig()->logging->lifecycle) {
			log::debug( 'Framework Lifecycle', '-Router- determine route' );
		}
		$routeInfo = $routeDispatcher->dispatch( $this->getHttpMethod(), $this->getUri() );
		switch( $routeInfo[ 0 ] ) {
			case \FastRoute\Dispatcher::NOT_FOUND:
				// ... 404 Not Found
				throw new \gcgov\framework\exceptions\routeException ( 'URL Not Found', 404 );
			case \FastRoute\Dispatcher::METHOD_NOT_ALLOWED:
				// ... 405 Method Not Allowed
				throw new \gcgov\framework\exceptions\routeException ( 'Method Not Allowed', 405 );
			case \FastRoute\Dispatcher::FOUND:
				if(config::getEnvironmentConfig()->logging->lifecycle) {
					log::debug( 'Framework Lifecycle', '-Router- found matching route' );
				}
				//build route handler to return to the framework renderer
				/** @var \gcgov\framework\models\routeHandler $routeHandler */
				$routeHandler            = $routeInfo[ 1 ];
				$routeHandler->arguments = $routeInfo[ 2 ];

				if(config::getEnvironmentConfig()->logging->lifecycle) {
					log::debug( 'Framework Lifecycle', '-Router- running framework authentication' );
				}
				if( !$routeHandler->authentication ) {
					if(config::getEnvironmentConfig()->logging->lifecycle) {
						log::debug( 'Framework Lifecycle', '-Router- no authentication required for route' );
					}
					return $routeHandler;
				}

				if(config::getEnvironmentConfig()->logging->lifecycle) {
					log::debug( 'Framework Lifecycle', '-Router- run app\router authentication()' );
				}
				$appAllowRoute = $this->appRouter->authentication( $routeHandler );
				if( !$appAllowRoute ) {
					if(config::getEnvironmentConfig()->logging->lifecycle) {
						log::debug( 'Framework Lifecycle', '-Router- app\router authentication() returned false; raising route exception' );
					}
					throw new \gcgov\framework\exceptions\routeException ( 'Authentication failed', 401 );
				}

				$runServiceRouting = true;
				if(method_exists($this->appRouter, 'getRunFrameworkServiceRouteAuthentication')) {
					$runServiceRouting = $this->appRouter->getRunFrameworkServiceRouteAuthentication( $routeHandler );
				}
				if($runServiceRouting) {
					if(config::getEnvironmentConfig()->logging->lifecycle) {
						log::debug( 'Framework Lifecycle', '-Router- run service routers authentication()' );
					}
					foreach($this->serviceRouters as $serviceRouter) {
						if(config::getEnvironmentConfig()->logging->lifecycle) {
							log::debug( 'Framework Lifecycle', '-Router- run framework\services\\' . get_class( $serviceRouter ) . '\router authentication()' );
						}
						$serviceAllowRoute = $serviceRouter->authentication( $routeHandler );
						if(!$serviceAllowRoute) {
							if(config::getEnvironmentConfig()->logging->lifecycle) {
								log::debug( 'Framework Lifecycle', '-Router- framework\services\\' . get_class( $serviceRouter ) . '\router authentication() returned false; raising route exception' );
							}
							throw new \gcgov\framework\exceptions\routeException ( 'Authentication failed', 401 );
						}
					}
				}

				if(config::getEnvironmentConfig()->logging->lifecycle) {
					log::debug( 'Framework Lifecycle', '-Router- return route handler to framework\framework' );
				}
				//return rendered
				return $routeHandler;
		}

		http_response_code( 500 );
		throw new \gcgov\framework\exceptions\routeException( 'Routing failed', 500 );

	}


	/**
	 * The routes this SAPI may dispatch: every route under the PHP CLI, and every route
	 * except the CLI routes under any other SAPI.
	 *
	 * A CLI route is registered under the method "CLI" and is never authenticated. The
	 * dispatcher matched it on $_SERVER['REQUEST_METHOD'] alone — a value the client
	 * chooses over HTTP. A web server forwards any method token to PHP, so
	 * `curl -X CLI https://host/cli/cleanup` ran the route with no token. Whatever a CLI
	 * route does (mint a token, send email, rewrite records) was open to anyone who could
	 * reach the web server.
	 *
	 * PHP_SAPI is compiled into the binary and no request can change it, so it decides.
	 * Removing the routes from the table, rather than refusing the method, means the
	 * answer does not depend on how the method is spelled or on what a proxy rewrites: a
	 * request for a CLI-only path gets the same 404 as a path that does not exist.
	 *
	 * A route registered for both (['GET', 'CLI']) keeps its HTTP methods.
	 *
	 * The check holds for a web SAPI (cgi-fcgi under IIS, fpm-fcgi, apache2handler,
	 * cli-server). An application server that serves HTTP from a long-running PHP CLI
	 * process reports "cli" and is outside this guarantee; the framework does not run
	 * under one.
	 *
	 * Pure and public so the rule is testable with synthetic routes.
	 *
	 * @param  \gcgov\framework\models\route[]  $routes
	 *
	 * @return \gcgov\framework\models\route[]
	 */
	public static function routesForSapi( array $routes, string $sapi ): array {
		if( $sapi===self::CLI_SAPI ) {
			return $routes;
		}

		$kept = [];
		foreach( $routes as $route ) {
			$methods     = (array)$route->httpMethod;
			$httpMethods = array_values( array_filter( $methods, static fn( mixed $method ): bool => strtoupper( (string)$method )!==self::CLI_METHOD ) );

			if( count( $httpMethods )===count( $methods ) ) {
				$kept[] = $route;
				continue;
			}
			if( count( $httpMethods )===0 ) {
				continue;
			}

			$httpOnly             = clone $route;
			$httpOnly->httpMethod = $httpMethods;
			$kept[]               = $httpOnly;
		}

		return $kept;
	}


	/**
	 * Build the full merged route table (service routes first, then app routes) without
	 * dispatching a request. Used by the gf CLI to enumerate routes.
	 *
	 * @param string[] $serviceNamespaces Namespaces returned by \app\app::registerFrameworkServiceNamespaces()
	 *
	 * @return \gcgov\framework\models\route[]
	 * @throws \gcgov\framework\exceptions\routeException
	 * @throws \gcgov\framework\exceptions\configException Missing/invalid app/config/environment.json
	 */
	public static function getMergedRoutes( array $serviceNamespaces ): array {
		return ( new self( $serviceNamespaces ) )->getRoutes();
	}


	/**
	 * @return \gcgov\framework\models\route[]
	 */
	private function getRoutes(): array {
		$routes = [];

		foreach($this->serviceRouters as $serviceRouter) {
			if(config::getEnvironmentConfig()->logging->lifecycle) {
				log::debug( 'Framework Lifecycle', '-Router- get service routes' );
			}
			$serviceRoutes = $serviceRouter->getRoutes();
			$routes = array_merge( $routes, $serviceRoutes );
		}

		if(config::getEnvironmentConfig()->logging->lifecycle) {
			log::debug( 'Framework Lifecycle', '-Router- get app routes' );
		}
		$appRoutes = $this->appRouter->getRoutes();
		$routes = array_merge( $routes, $appRoutes );

		return $routes;
	}


	private function getUri(): string {

		$uri = $_SERVER[ 'REQUEST_URI' ];

		// Strip query string (?foo=bar) and decode URI
		if( false!==$pos = strpos( $uri, '?' ) ) {
			$uri = substr( $uri, 0, $pos );
		}
		$uri = rawurldecode( $uri );

		return $uri;
	}


	private function getHttpMethod(): string {
		return $_SERVER[ 'REQUEST_METHOD' ];
	}

}
