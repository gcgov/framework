<?php
namespace gcgov\framework\services\mongodb\tools;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;
use Spatie\TypeScriptTransformer\Data\TransformationContext;
use Spatie\TypeScriptTransformer\PhpNodes\PhpClassNode;
use Spatie\TypeScriptTransformer\Transformed\Transformed;
use Spatie\TypeScriptTransformer\Transformed\Untransformable;
use Spatie\TypeScriptTransformer\Transformers\EnumTransformer;

/**
 * Transforms only the enums marked #[TypeScript], as typescript-transformer 2 did.
 *
 * The EnumTransformer of version 3 transforms every enum in the scanned directories. The
 * framework scans its whole src directory and the whole application directory, so that
 * would export enums nobody asked for, such as the framework's own typeMapType.
 * The #[TypeScript] name argument still applies: the transformation context carries it.
 */
final class attributedEnumTransformer extends EnumTransformer {

	public function transform( PhpClassNode $phpClassNode, TransformationContext $context ): Transformed|Untransformable {
		if( count( $phpClassNode->getAttributes( TypeScript::class ) ) === 0 ) {
			return Untransformable::create();
		}

		return parent::transform( $phpClassNode, $context );
	}

}
