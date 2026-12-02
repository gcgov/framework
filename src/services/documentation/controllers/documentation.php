<?php

namespace gcgov\framework\services\documentation\controllers;

use gcgov\framework\config;
use gcgov\framework\interfaces\controller;
use gcgov\framework\models\controllerDataResponse;
use JetBrains\PhpStorm\NoReturn;

class documentation implements controller {

	public function __construct() {

	}


	#[NoReturn]
	public function yaml(): void {
		$yaml = $this->buildYaml();
		header( 'Content-Type: text/x-yaml' );
		echo $yaml;
		die();
	}


	/**
	 * Builds the OpenAPI document with the swagger-php 7 Builder.
	 *
	 * Two settings keep the document the same as the one swagger-php 6 produced:
	 * - OpenAPI 3.0.0, because swagger-php 7 emits 3.1.0 by default.
	 * - The Cleanup augmenter is off, because swagger-php 7 otherwise drops every component
	 *   that no path references. Most framework schemas (_meta, audit, gridfs, ...) are
	 *   documented for client code generation, not referenced from a path.
	 *
	 * Build messages of level warning and above go to the framework log, channel
	 * "documentation". Under swagger-php 6 they were PHP warnings.
	 *
	 * @throws \gcgov\framework\exceptions\configException
	 */
	private function buildYaml(): string {
		$finder = new \OpenApi\Utils\SourceFinder( $this->getScanDirectories(), $this->getExcludeDirectoriesFiles(), '*.php' );

		return ( new \OpenApi\Builder( $this->getBuildLogger() ) )
			->setVersion( '3.0.0' )
			->withAugmenters( function( \OpenApi\Utils\Pipeline $pipeline ): void {
				$pipeline->get( \OpenApi\Augmenter\Cleanup::class )->setEnabled( false );
			} )
			->addSource( $finder )
			->build()
			->toYaml();
	}


	private function getBuildLogger(): \Psr\Log\LoggerInterface {
		return new class extends \Psr\Log\AbstractLogger {

			private const array FORWARDED_LEVELS = [
				\Psr\Log\LogLevel::WARNING,
				\Psr\Log\LogLevel::ERROR,
				\Psr\Log\LogLevel::CRITICAL,
				\Psr\Log\LogLevel::ALERT,
				\Psr\Log\LogLevel::EMERGENCY,
			];

			/**
			 * @param mixed   $level
			 * @param mixed[] $context
			 */
			public function log( $level, string|\Stringable $message, array $context = [] ): void {
				if( in_array( $level, self::FORWARDED_LEVELS, true ) ) {
					\gcgov\framework\services\log::warning( 'documentation', (string)$message );
				}
			}

		};
	}


	/**
	 * The application's own source, plus the framework's.
	 *
	 * The framework directory is derived from this file rather than guessed at
	 * vendor/gcgov/framework, so it is correct whether the framework is installed from
	 * Packagist or symlinked from a path repository during development. Under a path
	 * repository the old hardcoded vendor path did not exist and was silently dropped by
	 * the file_exists filter below, so nothing of the framework was documented in
	 * development.
	 *
	 * Scanning the framework's src/services now also picks up the Framework Services'
	 * own annotations. As separate packages they were simply never in this list, so
	 * their endpoints never reached the document.
	 *
	 * @return string[]
	 */
	private function getScanDirectories(): array {
		$frameworkSrc = dirname( __DIR__, 3 );

		$directoriesToScan = [
			config::getAppDir(),
			$frameworkSrc . '/controllers',
			$frameworkSrc . '/exceptions',
			$frameworkSrc . '/models',
			$frameworkSrc . '/services'
		];

		foreach( $directoriesToScan as $i => $directory ) {
			if( !file_exists( $directory ) ) {
				unset( $directoriesToScan[ $i ] );
			}
		}

		return array_values( $directoriesToScan );
	}


	/**
	 * An application that defines its own user model replaces the framework's, so the
	 * framework's must not also appear in the document as a second schema of the same name.
	 *
	 * @return string[]
	 * @throws \gcgov\framework\exceptions\configException
	 */
	private function getExcludeDirectoriesFiles(): array {
		$frameworkSrc = dirname( __DIR__, 3 );

		$exclusions = [];

		// No blanket {root}/vendor exclusion. Under a normal Composer install the framework
		// itself lives at {root}/vendor/gcgov/framework, so excluding the whole tree was a
		// prefix match over every framework path just added to the scan list — the
		// Framework Service annotations this class exists to publish were added and then
		// immediately dropped again, and only a symlinked development checkout behaved as
		// documented. The scan list is explicit (see getScanDirectories()), so nothing under
		// vendor is reached except the framework, which is what we want reached.

		// A Framework Service that is not enabled contributes no routes, so documenting its
		// annotations would advertise endpoints that 404.
		$services = config::getServices();
		if( $services->auth===null ) {
			$exclusions[] = $frameworkSrc . '/services/auth';
		}
		else {
			$exclusions[] = $frameworkSrc . '/services/auth/providers/' . ( $services->auth->isOauth() ? 'msFront' : 'oauth' );
		}
		if( $services->userCrud===null ) {
			$exclusions[] = $frameworkSrc . '/services/userCrud';
		}
		if( $services->documentation===null ) {
			$exclusions[] = $frameworkSrc . '/services/documentation';
		}

		if( class_exists( '\app\models\user' ) ) {
			$exclusions[] = $frameworkSrc . '/services/mongodb/models/auth/user.php';
		}

		if( class_exists( '\app\models\authUser' ) ) {
			$exclusions[] = $frameworkSrc . '/models/authUser.php';
		}

		return $exclusions;
	}


	public function routes(): controllerDataResponse {
		$routes = [];
		return new controllerDataResponse( $routes );
	}


	/**
	 * Processed after lifecycle is complete with this instance
	 */
	public static function _after(): void {
	}


	/**
	 * Processed prior to __constructor() being called
	 */
	public static function _before(): void {
	}

}
