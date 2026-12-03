<?php
namespace gcgov\framework\services\mongodb\tools;


use gcgov\framework\config;
use Spatie\TypeScriptTransformer\Transformers\AttributedClassTransformer;
use Spatie\TypeScriptTransformer\TypeScriptTransformer;
use Spatie\TypeScriptTransformer\TypeScriptTransformerConfigFactory;
use Spatie\TypeScriptTransformer\Writers\FlatModuleWriter;

class helpers {

	/**
	 * @param  \MongoDB\BSON\ObjectId|string  $_id
	 * @param  string                         $modelExceptionMessage
	 *
	 * @return \MongoDB\BSON\ObjectId
	 * @throws \gcgov\framework\exceptions\modelException
	 */
	public static function stringToObjectId( \MongoDB\BSON\ObjectId|string $_id, string $modelExceptionMessage = 'Invalid _id' ) : \MongoDB\BSON\ObjectId {
		if( is_string( $_id ) ) {
			try {
				$_id = new \MongoDB\BSON\ObjectId( $_id );
			}
			catch( \MongoDB\Driver\Exception\InvalidArgumentException $e ) {
				throw new \gcgov\framework\exceptions\modelException( $modelExceptionMessage, 400 );
			}
		}

		return $_id;
	}


	/**
	 * @param  string|\stdClass  $json
	 * @param  string            $modelExceptionMessage
	 * @param  int               $modelExceptionCode
	 *
	 * @return \stdClass|\stdClass[]
	 * @throws \gcgov\framework\exceptions\modelException
	 */
	public static function jsonToObject( string|\stdClass $json, string $modelExceptionMessage = 'Malformed JSON', int $modelExceptionCode = 400 ) : \stdClass|array {
		if( is_string( $json ) ) {
			try {
				$decoded = json_decode( $json, false, 512, JSON_THROW_ON_ERROR );
			}
			catch( \JsonException $e ) {
				throw new \gcgov\framework\exceptions\modelException( $modelExceptionMessage, $modelExceptionCode, $e );
			}

			if( !( $decoded instanceof \stdClass ) && !is_array( $decoded ) ) {
				throw new \gcgov\framework\exceptions\modelException( $modelExceptionMessage, $modelExceptionCode );
			}

			return $decoded;
		}

		return $json;
	}


	/**
	 * Writes a TypeScript type for every class and enum marked #[TypeScript], in the framework
	 * source and in the application directory, to one file.
	 *
	 * ObjectId and every DateTimeInterface become string, as they do in JSON output. The file
	 * is the only thing written: there is no manifest, so nothing else in its directory is
	 * read, replaced or removed.
	 *
	 * @param string $typescriptFilePathName Path of the .ts file to write, e.g. `{frontend}/src/types/models.ts`
	 *
	 * @throws \gcgov\framework\exceptions\modelException
	 */
	public static function convertModelsToTypescript( string $typescriptFilePathName ): bool {
		try {
			$config = TypeScriptTransformerConfigFactory::create()
				->transformDirectories( ...self::getTypescriptSourceDirectories() )
				->transformer( new attributedEnumTransformer(), new AttributedClassTransformer() )
				->replaceType( \DateTimeInterface::class, 'string' )
				->replaceType( \MongoDB\BSON\ObjectId::class, 'string' )
				->writer( new FlatModuleWriter( basename( $typescriptFilePathName ) ) )
				->outputDirectory( dirname( $typescriptFilePathName ) )
				->withoutManifest();

			TypeScriptTransformer::create( $config )->execute();
			return true;
		}
		catch( \Exception $e ) {
			throw new \gcgov\framework\exceptions\modelException( 'Failed to convert', 400, $e );
		}
	}


	/**
	 * The framework's src directory, derived from this file so that it is correct under a
	 * Composer install and under a symlinked path repository alike, plus the application's
	 * app directory when it exists.
	 *
	 * @return string[]
	 */
	private static function getTypescriptSourceDirectories(): array {
		$directories = [ dirname( __DIR__, 3 ) ];

		try {
			$appDirectory = config::getAppDir();
			if( is_dir( $appDirectory ) ) {
				$directories[] = $appDirectory;
			}
		}
		catch( \ReflectionException ) {
			// No \app\app class, so no application to scan: the framework repository itself.
		}

		return $directories;
	}

}
