<?php

declare(strict_types=1);

namespace gcgov\framework\tests\Unit\Cli;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Process-level smoke test: bin/gf must boot and list commands even when run
 * outside an application (here: inside the framework repo itself), proving
 * lazy app discovery never breaks the tool.
 */
#[CoversNothing]
final class GfBinSmokeTest extends TestCase {

	public function testGfListRunsOutsideAnApplication(): void {
		$frameworkRoot = dirname( __DIR__, 3 );
		if( !file_exists( $frameworkRoot . '/vendor/autoload.php' ) ) {
			$this->markTestSkipped( 'framework vendor/ not installed' );
		}

		$process = new Process( [ PHP_BINARY, $frameworkRoot . '/bin/gf', 'list', '--no-ansi' ], $frameworkRoot );
		$process->run();

		$this->assertSame( 0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput() );
		$this->assertMatchesRegularExpression( '/^\s+cli\s+Run an application CLI route/m', $process->getOutput() );
		$this->assertStringContainsString( 'db:run', $process->getOutput() );

		// The bare listing folds cli:list into the cli line; the namespace listing names it.
		$process = new Process( [ PHP_BINARY, $frameworkRoot . '/bin/gf', 'list', 'cli', '--no-ansi' ], $frameworkRoot );
		$process->run();

		$this->assertSame( 0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput() );
		$this->assertStringContainsString( 'cli:list', $process->getOutput() );
	}

	public function testGfSpaceSeparatedCommandNameResolves(): void {
		$frameworkRoot = dirname( __DIR__, 3 );
		if( !file_exists( $frameworkRoot . '/vendor/autoload.php' ) ) {
			$this->markTestSkipped( 'framework vendor/ not installed' );
		}

		$process = new Process( [ PHP_BINARY, $frameworkRoot . '/bin/gf', 'db', 'run', '--help', '--no-ansi' ], $frameworkRoot );
		$process->run();

		$this->assertSame( 0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput() );
		$this->assertStringContainsString( 'db:run', $process->getOutput() );
	}

}
