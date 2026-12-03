<?php

declare(strict_types=1);

namespace gcgov\framework\tests\Unit\Services\MongoDB\Tools;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use MongoDB\BSON\ObjectId;
use gcgov\framework\services\mongodb\tools\helpers;
use gcgov\framework\exceptions\modelException;

#[CoversClass(helpers::class)]
final class HelpersTest extends TestCase {

	public function testStringToObjectIdAcceptsValidHexString(): void {
		$id = helpers::stringToObjectId( '507f1f77bcf86cd799439011' );
		$this->assertInstanceOf( ObjectId::class, $id );
		$this->assertSame( '507f1f77bcf86cd799439011', (string) $id );
	}

	public function testStringToObjectIdPassesThroughExistingObjectId(): void {
		$existing = new ObjectId();
		$result = helpers::stringToObjectId( $existing );
		$this->assertSame( $existing, $result );
	}

	public function testStringToObjectIdThrowsModelExceptionForInvalidString(): void {
		try {
			helpers::stringToObjectId( 'not-valid' );
			$this->fail( 'Expected modelException' );
		}
		catch ( modelException $e ) {
			$this->assertSame( 400, $e->getCode() );
			$this->assertSame( 'Invalid _id', $e->getMessage() );
		}
	}

	public function testStringToObjectIdUsesCustomMessage(): void {
		try {
			helpers::stringToObjectId( 'bad', 'Custom error' );
			$this->fail( 'Expected modelException' );
		}
		catch ( modelException $e ) {
			$this->assertSame( 'Custom error', $e->getMessage() );
		}
	}

	public function testJsonToObjectParsesJsonString(): void {
		$result = helpers::jsonToObject( '{"name":"Alice","age":30}' );
		$this->assertInstanceOf( \stdClass::class, $result );
		$this->assertSame( 'Alice', $result->name );
	}

	public function testJsonToObjectPassesThroughObject(): void {
		$obj = new \stdClass();
		$obj->name = 'Bob';
		$this->assertSame( $obj, helpers::jsonToObject( $obj ) );
	}

	public function testJsonToObjectThrowsForInvalidJson(): void {
		try {
			helpers::jsonToObject( '{not-valid-json' );
			$this->fail( 'Expected modelException' );
		}
		catch ( modelException $e ) {
			$this->assertSame( 400, $e->getCode() );
		}
	}

	public function testJsonToObjectUsesCustomMessageAndCode(): void {
		try {
			helpers::jsonToObject( 'not json', 'Bad JSON', 422 );
			$this->fail( 'Expected modelException' );
		}
		catch ( modelException $e ) {
			$this->assertSame( 'Bad JSON', $e->getMessage() );
			$this->assertSame( 422, $e->getCode() );
		}
	}

	public function testConvertModelsToTypescriptWritesTheAttributedFrameworkTypes(): void {
		$directory = sys_get_temp_dir() . '/gf-typescript-' . bin2hex( random_bytes( 6 ) );
		mkdir( $directory );
		file_put_contents( $directory . '/unrelated.ts', 'export const keep = true;' );

		try {
			$this->assertTrue( helpers::convertModelsToTypescript( $directory . '/models.ts' ) );

			$typescript = (string)file_get_contents( $directory . '/models.ts' );
			$this->assertStringContainsString( 'export type IMeta = {', $typescript );
			$this->assertStringContainsString( 'fields: Record<string, IMetaUiField>', $typescript );
			$this->assertStringContainsString( 'labels: Record<string, string>', $typescript );
			$this->assertStringContainsString( 'export type IAudit = {', $typescript );
			$this->assertMatchesRegularExpression( '/^_id: string,$/m', $typescript, 'ObjectId is written as string' );
			$this->assertMatchesRegularExpression( '/^dateTimeStamp: string,$/m', $typescript, 'DateTimeInterface is written as string' );
			$this->assertStringNotContainsString( 'typeMapType', $typescript, 'an enum without #[TypeScript] stays out' );

			// The writer touches only its own file: no manifest, nothing else replaced or removed.
			$files = array_values( array_diff( scandir( $directory ) ?: [], [ '.', '..' ] ) );
			sort( $files );
			$this->assertSame( [ 'models.ts', 'unrelated.ts' ], $files );
			$this->assertSame( 'export const keep = true;', file_get_contents( $directory . '/unrelated.ts' ) );
		}
		finally {
			array_map( 'unlink', glob( $directory . '/*' ) ?: [] );
			rmdir( $directory );
		}
	}

}
