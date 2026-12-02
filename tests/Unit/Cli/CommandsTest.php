<?php

declare(strict_types=1);

namespace gcgov\framework\tests\Unit\Cli;

use gcgov\framework\cli\appContext;
use gcgov\framework\cli\application;
use gcgov\framework\cli\commands\certGenerateAuthCommand;
use gcgov\framework\cli\commands\cliListCommand;
use gcgov\framework\cli\commands\completionPowershellCommand;
use gcgov\framework\cli\commands\envCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(cliListCommand::class)]
#[CoversClass(certGenerateAuthCommand::class)]
#[CoversClass(completionPowershellCommand::class)]
#[CoversClass(envCommand::class)]
final class CommandsTest extends TestCase {

	private string $tempRootDir = '';

	protected function setUp(): void {
		// fake app tree; \app\app and \app\router are the tests/bootstrap.php stubs
		$this->tempRootDir = sys_get_temp_dir() . '/gcgov-commands-test-' . uniqid();
		mkdir( $this->tempRootDir . '/vendor', 0777, true );
		mkdir( $this->tempRootDir . '/app/config', 0777, true );
		touch( $this->tempRootDir . '/vendor/autoload.php' );
		touch( $this->tempRootDir . '/app/app.php' );
		touch( $this->tempRootDir . '/composer.json' );

		// route gf's app-root detection at the fake tree, independent of cwd
		appContext::$composerAutoloadPath = $this->tempRootDir . '/vendor/autoload.php';
	}

	protected function tearDown(): void {
		appContext::$composerAutoloadPath = null;
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->tempRootDir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach( $iterator as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( $this->tempRootDir );
	}

	public function testCliListShowsCliRoutesWithDescriptions(): void {
		$commandTester = new CommandTester( new cliListCommand() );
		$exitCode      = $commandTester->execute( [] );

		$this->assertSame( 0, $exitCode );
		$display = $commandTester->getDisplay();
		$this->assertStringContainsString( '/cli/cleanup', $display );
		$this->assertStringContainsString( 'Clean up temp records', $display );
		$this->assertStringContainsString( '/cli/report', $display );
		$this->assertStringNotContainsString( '/widget', $display );
	}






	public function testCertGenerateAuthCreatesKeypairsAndGuidsJson(): void {
		if( !extension_loaded( 'openssl' ) ) {
			$this->markTestSkipped( 'ext-openssl not loaded' );
		}

		$commandTester = new CommandTester( new certGenerateAuthCommand() );
		$exitCode      = $commandTester->execute( [ '--count' => '2', '--yes' => true ] );

		$this->assertSame( 0, $exitCode );

		$certificateDir = $this->tempRootDir . '/srv/jwtCertificates';
		$guids          = json_decode( (string)file_get_contents( $certificateDir . '/guids.json' ), true );
		$this->assertIsArray( $guids );
		$this->assertCount( 2, $guids );

		foreach( $guids as $guid ) {
			// Provisioning lowercases every secret filename it writes to the host, so the
			// GUID inside the filename — and its guids.json spelling — must already be
			// lowercase, or jwtAuth looks up a file that does not exist there.
			$this->assertSame( strtolower( (string)$guid ), $guid, 'key GUIDs must be lowercase' );
			$this->assertFileExists( $certificateDir . '/private-' . $guid . '.pem' );
			$this->assertFileExists( $certificateDir . '/public-' . $guid . '.pem' );
			$publicKey = openssl_pkey_get_public( (string)file_get_contents( $certificateDir . '/public-' . $guid . '.pem' ) );
			$this->assertNotFalse( $publicKey, 'generated public key must be readable by openssl' );
			$privateKey = openssl_pkey_get_private( (string)file_get_contents( $certificateDir . '/private-' . $guid . '.pem' ) );
			$this->assertNotFalse( $privateKey, 'generated private key must be readable by openssl' );
		}

		$this->assertFileExists( $certificateDir . '/.gitignore', 'gitignore is copied from the jwtAuth service directory' );
	}

	/**
	 * The private key signs every token the application issues. Written under the process
	 * umask it was readable by every account on the host.
	 */
	public function testCertGenerateAuthWritesPrivateKeysOwnerOnly(): void {
		if( !extension_loaded( 'openssl' ) ) {
			$this->markTestSkipped( 'ext-openssl not loaded' );
		}
		if( DIRECTORY_SEPARATOR==='\\' ) {
			$this->markTestSkipped( 'POSIX permission bits do not apply on Windows' );
		}

		$commandTester = new CommandTester( new certGenerateAuthCommand() );
		$this->assertSame( 0, $commandTester->execute( [ '--count' => '1', '--yes' => true ] ) );

		$certificateDir = $this->tempRootDir . '/srv/jwtCertificates';
		foreach( glob( $certificateDir . '/private-*.pem' ) ?: [] as $privateKey ) {
			clearstatcache( true, $privateKey );
			$this->assertSame( 0600, fileperms( $privateKey ) & 0777, basename( $privateKey ) . ' must be readable by its owner only' );
		}
		$this->assertNotEmpty( glob( $certificateDir . '/private-*.pem' ) ?: [] );
	}


	/** A configured jwtAuth.keyPath wins, and a relative one anchors to the app root. */
	public function testCertGenerateAuthHonorsAConfiguredKeyPath(): void {
		if( !extension_loaded( 'openssl' ) ) {
			$this->markTestSkipped( 'ext-openssl not loaded' );
		}

		file_put_contents( $this->tempRootDir . '/config.json', json_encode( [ 'jwtAuth' => [ 'keyPath' => 'srv/authKeys' ] ] ) );

		$commandTester = new CommandTester( new certGenerateAuthCommand() );
		$exitCode      = $commandTester->execute( [ '--count' => '1', '--yes' => true ] );

		$this->assertSame( 0, $exitCode );
		$this->assertFileExists( $this->tempRootDir . '/srv/authKeys/guids.json' );
	}


	/**
	 * `gf init` runs this command on a scaffold whose .env is still empty, so a failure
	 * to resolve UNRELATED references (MONGO_URI among them) must not block key
	 * generation — it needs only jwtAuth.keyPath.
	 */
	public function testCertGenerateAuthSucceedsWhenOnlyOtherReferencesAreUnresolved(): void {
		if( !extension_loaded( 'openssl' ) ) {
			$this->markTestSkipped( 'ext-openssl not loaded' );
		}

		file_put_contents( $this->tempRootDir . '/config.json', json_encode( [
			'type'    => '%env(GF_TEST_CERT_ABSENT)%',
			'jwtAuth' => [ 'keyPath' => 'srv/authKeys' ],
		] ) );

		$commandTester = new CommandTester( new certGenerateAuthCommand() );
		$exitCode      = $commandTester->execute( [ '--count' => '1', '--yes' => true ] );

		$this->assertSame( 0, $exitCode );
		$this->assertFileExists( $this->tempRootDir . '/srv/authKeys/guids.json', 'the configured keyPath must still be honored' );
	}


	/** Only when the keyPath reference ITSELF has no value does the default apply — loudly. */
	public function testCertGenerateAuthFallsBackToTheDefaultWhenTheKeyPathReferenceIsUnset(): void {
		if( !extension_loaded( 'openssl' ) ) {
			$this->markTestSkipped( 'ext-openssl not loaded' );
		}

		file_put_contents( $this->tempRootDir . '/config.json', json_encode( [
			'jwtAuth' => [ 'keyPath' => '%env(GF_TEST_CERT_KEYPATH_ABSENT)%' ],
		] ) );

		$commandTester = new CommandTester( new certGenerateAuthCommand() );
		$exitCode      = $commandTester->execute( [ '--count' => '1', '--yes' => true ] );

		$this->assertSame( 0, $exitCode );
		$this->assertFileExists( $this->tempRootDir . '/srv/jwtCertificates/guids.json' );
		$this->assertStringContainsString( 'GF_TEST_CERT_KEYPATH_ABSENT', $commandTester->getDisplay(), 'the fallback must name the unresolved variable' );
	}


	public function testCertGenerateAuthRegenerationReplacesOldKeys(): void {
		if( !extension_loaded( 'openssl' ) ) {
			$this->markTestSkipped( 'ext-openssl not loaded' );
		}

		$commandTester = new CommandTester( new certGenerateAuthCommand() );
		$commandTester->execute( [ '--count' => '1', '--yes' => true ] );
		$firstKeys = glob( $this->tempRootDir . '/srv/jwtCertificates/*.pem' );

		$commandTester->execute( [ '--count' => '1', '--yes' => true ] );
		$secondKeys = glob( $this->tempRootDir . '/srv/jwtCertificates/*.pem' );

		$this->assertCount( 2, (array)$firstKeys );
		$this->assertCount( 2, (array)$secondKeys );
		$this->assertNotSame( $firstKeys, $secondKeys );
	}

	public function testCompletionPowershellPrintsBridgeWithApiVersion(): void {
		$commandTester = new CommandTester( new completionPowershellCommand() );
		$exitCode      = $commandTester->execute( [] );

		$this->assertSame( 0, $exitCode );
		$display = $commandTester->getDisplay();
		$this->assertStringContainsString( 'Register-ArgumentCompleter', $display );
		$this->assertStringContainsString( '_complete', $display );
		$this->assertStringNotContainsString( '{{API_VERSION}}', $display );
		$this->assertStringContainsString( '-a' . \Symfony\Component\Console\Command\CompleteCommand::COMPLETION_API_VERSION, $display );
	}



	public function testDynamicRouteCompletionSuggestsCliRoutes(): void {
		$suggestions = \gcgov\framework\cli\commands\cliCommand::suggestCliRoutes( \Symfony\Component\Console\Completion\CompletionInput::fromTokens( [ 'gf', 'cli', '' ], 2 ) );

		$values = array_map( fn( $suggestion ) => (string)$suggestion, $suggestions );
		$this->assertContains( '/cli/cleanup', $values );
		$this->assertContains( '/cli/report', $values );
	}

	public function testApplicationRunsBareListInsideFakeApp(): void {
		$application = new application();
		$application->setAutoExit( false );

		$commandTester = new \Symfony\Component\Console\Tester\ApplicationTester( $application );
		$exitCode      = $commandTester->run( [ 'command' => 'list' ] );

		$this->assertSame( 0, $exitCode );
		$this->assertMatchesRegularExpression( '/^\s+cli\s+Run an application CLI route/m', $commandTester->getDisplay() );
		$this->assertStringContainsString( 'db:run', $commandTester->getDisplay() );
	}

	/**
	 * Since symfony/console 8.2 the bare listing folds a command such as cli:list into the
	 * line of its parent command, cli. The namespace listing still names it.
	 */
	public function testNamespaceListNamesSubCommandsOfARegisteredCommand(): void {
		$application = new application();
		$application->setAutoExit( false );

		foreach( [ 'cli' => 'cli:list', 'completion' => 'completion:powershell' ] as $namespace => $commandName ) {
			$commandTester = new \Symfony\Component\Console\Tester\ApplicationTester( $application );
			$exitCode      = $commandTester->run( [ 'command' => 'list', 'namespace' => $namespace ] );

			$this->assertSame( 0, $exitCode );
			$this->assertStringContainsString( $commandName, $commandTester->getDisplay() );
		}
	}

	public function testHelpForCliNamesItsListSubCommand(): void {
		$application = new application();
		$application->setAutoExit( false );

		$commandTester = new \Symfony\Component\Console\Tester\ApplicationTester( $application );
		$exitCode      = $commandTester->run( [ 'command' => 'help', 'command_name' => 'cli' ] );

		$this->assertSame( 0, $exitCode );
		$this->assertMatchesRegularExpression( '/Available sub-commands:\s+list\s+List the application\'s CLI routes/', $commandTester->getDisplay() );
	}

}
