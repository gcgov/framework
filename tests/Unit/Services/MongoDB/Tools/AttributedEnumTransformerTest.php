<?php

declare(strict_types=1);

namespace gcgov\framework\tests\Unit\Services\MongoDB\Tools;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;
use Spatie\TypeScriptTransformer\Data\TransformationContext;
use Spatie\TypeScriptTransformer\PhpNodes\PhpClassNode;
use Spatie\TypeScriptTransformer\Transformed\Transformed;
use Spatie\TypeScriptTransformer\Transformed\Untransformable;
use gcgov\framework\services\mongodb\tools\attributedEnumTransformer;

#[TypeScript( 'IAttributedFixture' )]
enum attributedEnumFixture: string {
	case open = 'open';
	case closed = 'closed';
}

enum unattributedEnumFixture: string {
	case a = 'a';
}

#[TypeScript]
final class attributedClassFixture {
	public string $name = '';
}

#[CoversClass(attributedEnumTransformer::class)]
final class AttributedEnumTransformerTest extends TestCase {

	public function testTransformsAnEnumMarkedTypeScriptUnderItsAttributeName(): void {
		$transformed = $this->transform( attributedEnumFixture::class );

		$this->assertInstanceOf( Transformed::class, $transformed );
		$this->assertSame( 'IAttributedFixture', $this->context( attributedEnumFixture::class )->name );
	}

	public function testLeavesAnEnumWithoutTheAttributeOut(): void {
		$this->assertInstanceOf( Untransformable::class, $this->transform( unattributedEnumFixture::class ) );
	}

	public function testLeavesAnAttributedClassToTheClassTransformer(): void {
		$this->assertInstanceOf( Untransformable::class, $this->transform( attributedClassFixture::class ) );
	}

	/**
	 * @param class-string $className
	 */
	private function transform( string $className ): Transformed|Untransformable {
		return ( new attributedEnumTransformer() )->transform( PhpClassNode::fromClassString( $className ), $this->context( $className ) );
	}

	/**
	 * @param class-string $className
	 */
	private function context( string $className ): TransformationContext {
		return TransformationContext::createFromPhpClass( PhpClassNode::fromClassString( $className ) );
	}

}
