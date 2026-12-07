<?php

use WP_CLI\Tests\TestCase;
use WP_CLI\ExitException;

/**
 * @phpstan-import-type UpdateOffer from CLI_Command
 */
class CLICommandTest extends TestCase {

	/**
	 * @var bool|mixed
	 */
	private $prev_capture_exit;

	/**
	 * @var \WP_CLI\Loggers\Base
	 */
	private $prev_logger;

	/**
	 * @var \WP_CLI\Loggers\Execution
	 */
	private $logger;

	/**
	 * @var array<string, mixed>
	 */
	private $prev_hooks = [];

	/**
	 * @var array<string, mixed>
	 */
	private $prev_runner_config = [];

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once WP_CLI_ROOT . '/php/commands/src/CLI_Command.php';
		WP_CLI\RequestsLibrary::register_autoloader();
	}

	public function setUp(): void {
		parent::setUp();

		// Save state.
		$class_wp_cli_capture_exit = new \ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$class_wp_cli_capture_exit->setAccessible( true );
		}
		$this->prev_capture_exit = $class_wp_cli_capture_exit->getValue();
		$class_wp_cli_capture_exit->setValue( null, true );

		$class_wp_cli_hooks = new \ReflectionProperty( 'WP_CLI', 'hooks' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$class_wp_cli_hooks->setAccessible( true );
		}
		/** @var array<string, mixed> $hooks */
		$hooks            = $class_wp_cli_hooks->getValue();
		$this->prev_hooks = $hooks;

		$runner        = WP_CLI::get_runner();
		$runner_config = new \ReflectionProperty( $runner, 'config' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$runner_config->setAccessible( true );
		}
		/** @var array<string, mixed> $current_config */
		$current_config           = (array) $runner_config->getValue( $runner );
		$this->prev_runner_config = $current_config;
		if ( ! array_key_exists( 'debug', $current_config ) ) {
			$current_config['debug'] = false;
			$runner_config->setValue( $runner, $current_config );
		}

		$this->prev_logger = WP_CLI::get_logger();
		$this->logger      = new WP_CLI\Loggers\Execution();
		WP_CLI::set_logger( $this->logger );
	}

	public function tearDown(): void {
		// Restore state.
		$class_wp_cli_capture_exit = new \ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$class_wp_cli_capture_exit->setAccessible( true );
		}
		$class_wp_cli_capture_exit->setValue( null, $this->prev_capture_exit );

		$class_wp_cli_hooks = new \ReflectionProperty( 'WP_CLI', 'hooks' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$class_wp_cli_hooks->setAccessible( true );
		}
		$class_wp_cli_hooks->setValue( null, $this->prev_hooks );

		$runner        = WP_CLI::get_runner();
		$runner_config = new \ReflectionProperty( $runner, 'config' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$runner_config->setAccessible( true );
		}
		$runner_config->setValue( $runner, $this->prev_runner_config );

		WP_CLI::set_logger( $this->prev_logger );

		parent::tearDown();
	}

	/**
	 * @param string     $memory_limit
	 * @param int|string $os_virtual_memory_kb
	 * @return void
	 */
	private function call_check_memory_limit( $memory_limit, $os_virtual_memory_kb = 'n/a' ) {
		$cli_command = new CLI_Command();
		$method      = new \ReflectionMethod( $cli_command, 'check_memory_limit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}
		$method->invoke( $cli_command, $memory_limit, $os_virtual_memory_kb );
	}

	/**
	 * @param int $kilobytes
	 * @return string
	 */
	private function call_format_kilobytes( $kilobytes ) {
		$cli_command = new CLI_Command();
		$method      = new \ReflectionMethod( $cli_command, 'format_kilobytes' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}
		/**
		 * @var string $result
		 */
		$result = $method->invoke( $cli_command, $kilobytes );

		return $result;
	}

	/**
	 * @param string $temp
	 * @param string $current_phar
	 * @return void
	 */
	private function call_replace_current_phar( $temp, $current_phar ) {
		$cli_command = new CLI_Command();
		$method      = new \ReflectionMethod( $cli_command, 'replace_current_phar' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}
		$method->invoke( $cli_command, $temp, $current_phar );
	}

	/**
	 * @param array<array-key, UpdateOffer> $updates
	 * @param bool                           $include_major
	 * @return UpdateOffer|null
	 */
	private function call_select_update_offer( $updates, $include_major ) {
		$cli_command = new CLI_Command();
		$method      = new \ReflectionMethod( $cli_command, 'select_update_offer' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}
		/**
		 * @var UpdateOffer|null $result
		 */
		$result = $method->invoke( $cli_command, $updates, $include_major );

		return $result;
	}

	/**
	 * @param string $update_type
	 * @param string $version
	 * @param string $status
	 * @return UpdateOffer
	 */
	private function update_offer( $update_type, $version, $status = 'available' ) {
		return [
			'version'      => $version,
			'update_type'  => $update_type,
			'package_url'  => "https://example.com/wp-cli-{$version}.phar",
			'status'       => $status,
			'requires_php' => '',
		];
	}

	public function testSelectUpdateOfferSkipsMajorByDefaultAndPicksMinor(): void {
		$updates = [
			'major' => $this->update_offer( 'major', '3.0.0' ),
			'minor' => $this->update_offer( 'minor', '2.12.0' ),
			'patch' => $this->update_offer( 'patch', '2.11.5' ),
		];

		$result = $this->call_select_update_offer( $updates, false );

		$this->assertSame( '2.12.0', $result['version'] ?? null );
		$this->assertSame( '', $this->logger->stdout );
	}

	public function testSelectUpdateOfferFallsBackToPatchWhenNoMinor(): void {
		$updates = [
			'major' => $this->update_offer( 'major', '3.0.0' ),
			'patch' => $this->update_offer( 'patch', '2.11.5' ),
		];

		$result = $this->call_select_update_offer( $updates, false );

		$this->assertSame( '2.11.5', $result['version'] ?? null );
		$this->assertSame( '', $this->logger->stdout );
	}

	public function testSelectUpdateOfferReturnsMajorWhenRequested(): void {
		$updates = [
			'major' => $this->update_offer( 'major', '3.0.0' ),
			'minor' => $this->update_offer( 'minor', '2.12.0' ),
		];

		$result = $this->call_select_update_offer( $updates, true );

		$this->assertSame( '3.0.0', $result['version'] ?? null );
		$this->assertSame( '', $this->logger->stdout );
	}

	public function testSelectUpdateOfferWithholdsLoneMajorByDefault(): void {
		$updates = [
			'major' => $this->update_offer( 'major', '3.0.0' ),
		];

		$result = $this->call_select_update_offer( $updates, false );

		$this->assertNull( $result );
		$this->assertSame(
			"A new major version (3.0.0) is available. Run `wp cli update --major` to update across major versions.\n",
			$this->logger->stdout
		);
	}

	public function testSelectUpdateOfferDoesNotHintUnavailableMajor(): void {
		$updates = [
			'major' => $this->update_offer( 'major', '3.0.0', 'unavailable' ),
			'minor' => $this->update_offer( 'minor', '2.12.0' ),
		];

		$result = $this->call_select_update_offer( $updates, false );

		$this->assertSame( '2.12.0', $result['version'] ?? null );
		$this->assertSame( '', $this->logger->stdout );
	}

	public function testReplaceCurrentPharNonWindowsSuccess(): void {
		if ( WP_CLI\Utils\is_windows() ) {
			$this->markTestSkipped( 'Not applicable on Windows' );
		}

		$temp         = tempnam( sys_get_temp_dir(), 'wp-cli-temp-' );
		$current_phar = tempnam( sys_get_temp_dir(), 'wp-cli-current-' );

		file_put_contents( $temp, 'new content' );
		file_put_contents( $current_phar, 'old content' );

		$this->call_replace_current_phar( $temp, $current_phar );

		$this->assertFileExists( $current_phar );
		$this->assertSame( 'new content', file_get_contents( $current_phar ) );
		$this->assertFileDoesNotExist( $temp );

		@unlink( $current_phar );
	}

	public function testReplaceCurrentPharNonWindowsFailure(): void {
		if ( WP_CLI\Utils\is_windows() ) {
			$this->markTestSkipped( 'Not applicable on Windows' );
		}

		$temp         = tempnam( sys_get_temp_dir(), 'wp-cli-temp-' );
		$current_phar = '/nonexistent/dir/wp-cli.phar'; // Invalid path to trigger rename failure.

		file_put_contents( $temp, 'new content' );

		$this->expectException( ExitException::class );

		try {
			$this->call_replace_current_phar( $temp, $current_phar );
		} finally {
			$this->assertFileDoesNotExist( $temp ); // Verify cleanup.
			$this->assertStringContainsString( 'Cannot move', $this->logger->stderr );
		}
	}

	public function testReplaceCurrentPharWindowsSuccess(): void {
		if ( ! WP_CLI\Utils\is_windows() ) {
			$this->markTestSkipped( 'Windows only test' );
		}

		$temp         = tempnam( sys_get_temp_dir(), 'wp-cli-temp-' );
		$current_phar = tempnam( sys_get_temp_dir(), 'wp-cli-current-' );
		$bak_file     = $current_phar . '.bak';

		file_put_contents( $temp, 'new content' );
		file_put_contents( $current_phar, 'old content' );
		file_put_contents( $bak_file, 'stale backup' );

		$this->call_replace_current_phar( $temp, $current_phar );

		$this->assertFileExists( $current_phar );
		$this->assertSame( 'new content', file_get_contents( $current_phar ) );
		$this->assertFileDoesNotExist( $temp );
		$this->assertFileDoesNotExist( $bak_file );

		@unlink( $current_phar );
	}

	public function testReplaceCurrentPharWindowsStaleBackupDeletionFailure(): void {
		if ( ! WP_CLI\Utils\is_windows() ) {
			$this->markTestSkipped( 'Windows only test' );
		}

		$temp         = tempnam( sys_get_temp_dir(), 'wp-cli-temp-' );
		$current_phar = tempnam( sys_get_temp_dir(), 'wp-cli-current-' );
		$bak_file     = $current_phar . '.bak';

		file_put_contents( $temp, 'new content' );
		file_put_contents( $current_phar, 'old content' );
		mkdir( $bak_file ); // Make it a directory to cause unlink failure.

		$this->expectException( ExitException::class );

		try {
			$this->call_replace_current_phar( $temp, $current_phar );
		} finally {
			$this->assertFileDoesNotExist( $temp ); // Verify cleanup.
			$this->assertFileExists( $bak_file ); // Stale backup is still there because unlink failed.
			$this->assertStringContainsString( 'Cannot remove existing backup', $this->logger->stderr );

			rmdir( $bak_file );
			@unlink( $current_phar );
		}
	}

	public function testReplaceCurrentPharWindowsRenameToBackupFailure(): void {
		if ( ! WP_CLI\Utils\is_windows() ) {
			$this->markTestSkipped( 'Windows only test' );
		}

		$temp         = tempnam( sys_get_temp_dir(), 'wp-cli-temp-' );
		$current_phar = '/nonexistent/dir/wp-cli.phar'; // Invalid path to trigger backup failure.

		file_put_contents( $temp, 'new content' );

		$this->expectException( ExitException::class );

		try {
			$this->call_replace_current_phar( $temp, $current_phar );
		} finally {
			$this->assertFileDoesNotExist( $temp ); // Verify cleanup.
			$this->assertStringContainsString( 'Cannot rename', $this->logger->stderr );
		}
	}

	public function testReplaceCurrentPharWindowsMoveFailureReverts(): void {
		if ( ! WP_CLI\Utils\is_windows() ) {
			$this->markTestSkipped( 'Windows only test' );
		}

		$temp         = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wp-cli-nonexistent-temp-' . uniqid();
		$current_phar = tempnam( sys_get_temp_dir(), 'wp-cli-current-' );
		$bak_file     = $current_phar . '.bak';

		file_put_contents( $current_phar, 'old content' );

		$this->expectException( ExitException::class );

		try {
			$this->call_replace_current_phar( $temp, $current_phar );
		} finally {
			$this->assertFileDoesNotExist( $temp );
			$this->assertFileExists( $current_phar ); // Reverted backup back to original.
			$this->assertSame( 'old content', file_get_contents( $current_phar ) );
			$this->assertFileDoesNotExist( $bak_file ); // Bak file is gone.
			$this->assertStringContainsString( 'Cannot move', $this->logger->stderr );
			$this->assertStringContainsString( 'The original Phar was successfully restored.', $this->logger->stderr );

			@unlink( $current_phar );
		}
	}

	public function testFormatKilobytesFormatsWholeUnitsWithoutDecimals(): void {
		$this->assertSame( '512K', $this->call_format_kilobytes( 512 ) );
		$this->assertSame( '1M', $this->call_format_kilobytes( 1024 ) );
		$this->assertSame( '768M', $this->call_format_kilobytes( 786432 ) );
		$this->assertSame( '2G', $this->call_format_kilobytes( 2097152 ) );
	}

	public function testFormatKilobytesFormatsFractionalUnits(): void {
		$this->assertSame( '1.5M', $this->call_format_kilobytes( 1536 ) );
	}

	public function testCheckMemoryLimitWarnsOnLowPhpMemoryLimitOnly(): void {
		$this->call_check_memory_limit( '256M', 'n/a' );

		$this->assertStringContainsString( 'PHP memory limit is set to 256M', $this->logger->stderr );
		$this->assertStringNotContainsString( 'ulimit', $this->logger->stderr );
	}

	public function testCheckMemoryLimitDoesNotWarnWhenPhpMemoryLimitIsSufficient(): void {
		$this->call_check_memory_limit( '1G', 'n/a' );

		$this->assertSame( '', $this->logger->stderr );
	}

	public function testCheckMemoryLimitDoesNotWarnWhenOsUlimitIsUnknownOrUnlimited(): void {
		$this->call_check_memory_limit( '748M', 'n/a' );
		$this->assertSame( '', $this->logger->stderr );

		$this->call_check_memory_limit( '748M', 'unlimited' );
		$this->assertSame( '', $this->logger->stderr );
	}

	/**
	 * Reproduces the scenario from https://github.com/wp-cli/wp-cli/issues/6326:
	 * a generous PHP memory_limit, but a tighter OS-level `ulimit -v` that
	 * causes "mmap() failed: Cannot allocate memory" regardless of memory_limit.
	 */
	public function testCheckMemoryLimitWarnsWhenOsUlimitIsMoreRestrictiveThanMemoryLimit(): void {
		$this->call_check_memory_limit( '748M', 262144 ); // 262144 KB == 256M.

		$this->assertStringContainsString( 'OS-level virtual memory limit (`ulimit -v`) is set to 256M', $this->logger->stderr );
		$this->assertStringContainsString( "lower than PHP's memory limit (748M)", $this->logger->stderr );
		$this->assertStringNotContainsString( 'PHP memory limit is set to 748M', $this->logger->stderr );
	}

	public function testCheckMemoryLimitDoesNotWarnWhenOsUlimitIsHigherThanMemoryLimit(): void {
		$this->call_check_memory_limit( '512M', 1048576 ); // 1048576 KB == 1G.

		$this->assertSame( '', $this->logger->stderr );
	}

	public function testCheckMemoryLimitWarnsWhenUnlimitedPhpMemoryLimitStillHitsRestrictiveOsUlimit(): void {
		$this->call_check_memory_limit( '-1', 262144 ); // 262144 KB == 256M.

		$this->assertStringContainsString( "lower than PHP's memory limit (unlimited)", $this->logger->stderr );
	}

	public function testCheckMemoryLimitDoesNotWarnWhenPhpMemoryLimitIsUnlimitedAndOsUlimitIsUnlimited(): void {
		$this->call_check_memory_limit( '-1', 'unlimited' );

		$this->assertSame( '', $this->logger->stderr );
	}

	/**
	 * @param \WpOrg\Requests\Response $response
	 * @param string                   $file
	 * @return void
	 */
	private function call_validate_download( $response, $file ) {
		$cli_command = new CLI_Command();
		$method      = new \ReflectionMethod( $cli_command, 'validate_download' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}
		$method->invoke( $cli_command, $response, $file );
	}

	/**
	 * @param string               $download_url
	 * @param string               $temp
	 * @param array<string, mixed> $assoc_args
	 * @return void
	 */
	private function call_download_phar( $download_url, $temp, $assoc_args = [] ) {
		$cli_command = new CLI_Command();
		$method      = new \ReflectionMethod( $cli_command, 'download_phar' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}
		$method->invoke( $cli_command, $download_url, $temp, $assoc_args );
	}

	/**
	 * @param string $file
	 * @param string $sha512_url
	 * @return void
	 */
	private function call_validate_hash( $file, $sha512_url ) {
		$cli_command = new CLI_Command();
		$method      = new \ReflectionMethod( $cli_command, 'validate_hash' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}
		$method->invoke( $cli_command, $file, $sha512_url );
	}

	/**
	 * @param int                   $status_code
	 * @param array<string, string> $headers
	 * @param bool                  $success
	 * @return \WpOrg\Requests\Response
	 */
	private function make_response( $status_code, $headers = [], $success = true ) {
		$response              = new \WpOrg\Requests\Response();
		$response->status_code = $status_code;
		$response->success     = $success;
		foreach ( $headers as $name => $value ) {
			$response->headers[ $name ] = $value;
		}
		return $response;
	}

	/**
	 * Registers a mock Requests transport via the http_request_options hook.
	 *
	 * @param callable $handler Receives ($url, $headers, $data, $options) and returns raw HTTP response string.
	 * @return void
	 */
	private function mock_http_transport( callable $handler ): void {
		$transport = new class( $handler ) implements \WpOrg\Requests\Transport {
			/**
			 * @var callable
			 */
			private $handler;

			public function __construct( callable $handler ) {
				$this->handler = $handler;
			}

			/**
			 * @param string              $url
			 * @param array<mixed>        $headers
			 * @param array<mixed>|string $data
			 * @param array<mixed>        $options
			 * @return string
			 */
			public function request( $url, $headers = [], $data = [], $options = [] ) {
				/** @var string $result */
				$result = ( $this->handler )( $url, $headers, $data, $options );
				return $result;
			}

			/**
			 * @param array<mixed> $requests
			 * @param array<mixed> $options
			 * @return array<mixed>
			 */
			public function request_multiple( $requests, $options ) {
				throw new \RuntimeException( 'Not implemented' );
			}

			public static function test( $capabilities = [] ) {
				return true;
			}
		};

		WP_CLI::add_hook(
			'http_request_options',
			static function ( $options ) use ( $transport ) {
				$options['transport'] = $transport;
				return $options;
			}
		);
	}

	public function testValidateDownloadErrorsOnNon200StatusCode(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		file_put_contents( $temp, '<html>503 Service Unavailable</html>' );

		$response = $this->make_response( 503, [], false );

		$this->expectException( ExitException::class );

		try {
			$this->call_validate_download( $response, $temp );
		} finally {
			$this->assertFileDoesNotExist( $temp );
			$this->assertStringContainsString( 'Failed to download release (HTTP code 503).', $this->logger->stderr );
		}
	}

	public function testValidateDownloadErrorsOn204NoContent(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		file_put_contents( $temp, 'some content' );

		$response = $this->make_response( 204, [], true );

		$this->expectException( ExitException::class );

		try {
			$this->call_validate_download( $response, $temp );
		} finally {
			$this->assertFileDoesNotExist( $temp );
			$this->assertStringContainsString( 'Failed to download release (HTTP code 204).', $this->logger->stderr );
		}
	}

	public function testValidateDownloadErrorsOnEmptyFile(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );

		$response = $this->make_response( 200, [ 'Content-Length' => '0' ] );

		$this->expectException( ExitException::class );

		try {
			$this->call_validate_download( $response, $temp );
		} finally {
			$this->assertFileDoesNotExist( $temp );
			$this->assertStringContainsString( 'the downloaded file is empty.', $this->logger->stderr );
		}
	}

	public function testValidateDownloadErrorsOnMissingFile(): void {
		$missing  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wp-cli-missing-' . uniqid();
		$response = $this->make_response( 200 );

		$this->expectException( ExitException::class );

		try {
			$this->call_validate_download( $response, $missing );
		} finally {
			$this->assertStringContainsString( 'Downloaded file could not be written to or read from disk', $this->logger->stderr );
		}
	}

	public function testValidateDownloadErrorsOnTruncatedFile(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		file_put_contents( $temp, 'partial-phar-bytes' );

		$response = $this->make_response( 200, [ 'Content-Length' => '5828830' ] );

		$this->expectException( ExitException::class );

		try {
			$this->call_validate_download( $response, $temp );
		} finally {
			$this->assertFileDoesNotExist( $temp );
			$this->assertStringContainsString(
				'downloaded file size (18 bytes) does not match expected Content-Length (5828830 bytes)',
				$this->logger->stderr
			);
		}
	}

	public function testValidateDownloadSucceedsWhenContentLengthMatches(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		$content = 'valid-phar-payload';
		file_put_contents( $temp, $content );

		$response = $this->make_response( 200, [ 'Content-Length' => (string) strlen( $content ) ] );

		$this->call_validate_download( $response, $temp );

		$this->assertFileExists( $temp );
		$this->assertSame( '', $this->logger->stderr );

		@unlink( $temp );
	}

	public function testValidateDownloadSkipsContentLengthCheckWhenCompressed(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		file_put_contents( $temp, 'decompressed-payload-larger-than-wire-size' );

		$response = $this->make_response(
			200,
			[
				'Content-Length'   => '10',
				'Content-Encoding' => 'gzip',
			]
		);

		$this->call_validate_download( $response, $temp );

		$this->assertFileExists( $temp );
		$this->assertSame( '', $this->logger->stderr );

		@unlink( $temp );
	}

	public function testValidateDownloadSucceedsWithoutContentLengthHeader(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		file_put_contents( $temp, 'chunked-transfer-payload' );

		$response = $this->make_response( 200 );

		$this->call_validate_download( $response, $temp );

		$this->assertFileExists( $temp );
		$this->assertSame( '', $this->logger->stderr );

		@unlink( $temp );
	}

	public function testDownloadPharCleansUpTempFileOnHttpError(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );

		$this->mock_http_transport(
			static function ( $url, $headers, $data, $options ) {
				if ( ! empty( $options['filename'] ) && is_string( $options['filename'] ) ) {
					file_put_contents( $options['filename'], 'Service Unavailable' );
				}
				return "HTTP/1.1 503 Service Unavailable\r\nContent-Type: text/plain\r\nContent-Length: 19";
			}
		);

		$this->expectException( ExitException::class );

		try {
			$this->call_download_phar( 'https://example.com/wp-cli.phar', $temp );
		} finally {
			$this->assertFileDoesNotExist( $temp );
			$this->assertStringContainsString( 'Failed to download release (HTTP code 503).', $this->logger->stderr );
		}
	}

	public function testDownloadPharCleansUpTempFileOnTransportException(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );

		$this->mock_http_transport(
			static function () {
				throw new \WpOrg\Requests\Exception( 'Connection reset by peer', 'curlerror' );
			}
		);

		$this->expectException( ExitException::class );

		try {
			$this->call_download_phar( 'https://example.com/wp-cli.phar', $temp );
		} finally {
			$this->assertFileDoesNotExist( $temp );
			$this->assertStringContainsString( "Failed to get url 'https://example.com/wp-cli.phar': Connection reset by peer.", $this->logger->stderr );
		}
	}

	public function testValidateHashSucceedsWithMatchingHash(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		file_put_contents( $temp, 'fake-phar-content' );
		$expected_hash = hash_file( 'sha512', $temp );
		$this->assertNotFalse( $expected_hash );

		$this->mock_http_transport(
			static function () use ( $expected_hash ) {
				return "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n\r\n" . strtoupper( $expected_hash ) . "\n";
			}
		);

		$this->call_validate_hash( $temp, 'https://example.com/wp-cli.phar.sha512' );

		$this->assertFileExists( $temp );
		$this->assertStringContainsString( "sha512 hash verified: {$expected_hash}", $this->logger->stdout );

		@unlink( $temp );
	}

	public function testValidateHashErrorsOnInvalidHashBody(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		file_put_contents( $temp, 'fake-phar-content' );

		$this->mock_http_transport(
			static function () {
				return "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\n\r\n<html><body>Blocked</body></html>";
			}
		);

		$this->expectException( ExitException::class );

		try {
			$this->call_validate_hash( $temp, 'https://example.com/wp-cli.phar.sha512' );
		} finally {
			$this->assertFileDoesNotExist( $temp );
			$this->assertStringContainsString( 'Invalid sha512 hash received for release.', $this->logger->stderr );
		}
	}

	public function testValidateHashErrorsOnNon200HashResponse(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		file_put_contents( $temp, 'fake-phar-content' );

		$this->mock_http_transport(
			static function () {
				return "HTTP/1.1 404 Not Found\r\nContent-Type: text/plain\r\n\r\nNot Found";
			}
		);

		$this->expectException( ExitException::class );

		try {
			$this->call_validate_hash( $temp, 'https://example.com/wp-cli.phar.sha512' );
		} finally {
			$this->assertFileDoesNotExist( $temp );
			$this->assertStringContainsString( "Couldn't access sha512 hash for release (HTTP code 404).", $this->logger->stderr );
		}
	}

	public function testValidateHashErrorsAndCleansUpOnMismatch(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		file_put_contents( $temp, 'fake-phar-content' );
		$wrong_hash = str_repeat( 'a', 128 );

		$this->mock_http_transport(
			static function () use ( $wrong_hash ) {
				return "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n\r\n{$wrong_hash}\n";
			}
		);

		$this->expectException( ExitException::class );

		try {
			$this->call_validate_hash( $temp, 'https://example.com/wp-cli.phar.sha512' );
		} finally {
			$this->assertFileDoesNotExist( $temp );
			$this->assertStringContainsString( 'sha512 hash for download', $this->logger->stderr );
			$this->assertStringContainsString( "is different than the release hash ({$wrong_hash}).", $this->logger->stderr );
		}
	}

	public function testValidateDownloadEscapesControlCharactersInDebugLog(): void {
		$runner        = WP_CLI::get_runner();
		$runner_config = new \ReflectionProperty( $runner, 'config' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$runner_config->setAccessible( true );
		}
		/** @var array<string, mixed> $current_config */
		$current_config          = (array) $runner_config->getValue( $runner );
		$current_config['debug'] = 'cli';
		$runner_config->setValue( $runner, $current_config );

		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		file_put_contents( $temp, 'valid-phar-payload' );

		$response = $this->make_response(
			200,
			[
				'Content-Length'   => "18\x1b[31m",
				'Content-Encoding' => "gzip\r\nInjected",
			]
		);

		$this->call_validate_download( $response, $temp );

		$this->assertStringNotContainsString( "\x1b", $this->logger->stderr );
		$this->assertStringContainsString( 'Content-Length: 18\033[31m', $this->logger->stderr );
		$this->assertStringContainsString( 'Content-Encoding: gzip\r\nInjected', $this->logger->stderr );

		@unlink( $temp );
	}

	public function testStagingFileCleanupDisarmsShutdownTracking(): void {
		$cli_command = new CLI_Command();
		$prop        = new \ReflectionProperty( $cli_command, 'staging_file' );
		$cleanup     = new \ReflectionMethod( $cli_command, 'cleanup_staging_file' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$prop->setAccessible( true );
			// @phpstan-ignore method.deprecated
			$cleanup->setAccessible( true );
		}

		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		$prop->setValue( $cli_command, $temp );

		$cleanup->invoke( $cli_command, $temp );

		$this->assertFileDoesNotExist( $temp );
		$this->assertNull( $prop->getValue( $cli_command ) );
	}

	public function testStagingFileCleanupRetainsTrackingWhenUnlinkFails(): void {
		$cli_command = new CLI_Command();
		$prop        = new \ReflectionProperty( $cli_command, 'staging_file' );
		$cleanup     = new \ReflectionMethod( $cli_command, 'cleanup_staging_file' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$prop->setAccessible( true );
			// @phpstan-ignore method.deprecated
			$cleanup->setAccessible( true );
		}

		$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wp-cli-dir-' . uniqid();
		mkdir( $dir );
		$prop->setValue( $cli_command, $dir );

		try {
			$cleanup->invoke( $cli_command, $dir );

			$this->assertDirectoryExists( $dir );
			$this->assertSame( $dir, $prop->getValue( $cli_command ) );
		} finally {
			rmdir( $dir );
		}
	}

	public function testValidateHashErrorsAndCleansUpOnTransportException(): void {
		$temp = tempnam( sys_get_temp_dir(), 'wp-cli-dl-' );
		$this->assertNotFalse( $temp );
		file_put_contents( $temp, 'fake-phar-content' );

		$this->mock_http_transport(
			static function () {
				throw new \WpOrg\Requests\Exception( 'Timed out', 'curlerror' );
			}
		);

		$this->expectException( ExitException::class );

		try {
			$this->call_validate_hash( $temp, 'https://example.com/wp-cli.phar.sha512' );
		} finally {
			$this->assertFileDoesNotExist( $temp );
			$this->assertStringContainsString( "Failed to get url 'https://example.com/wp-cli.phar.sha512': Timed out.", $this->logger->stderr );
		}
	}

	public function testValidateHashErrorsWhenLocalFileIsMissing(): void {
		$missing    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wp-cli-missing-' . uniqid();
		$valid_hash = str_repeat( 'b', 128 );

		$this->mock_http_transport(
			static function () use ( $valid_hash ) {
				return "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n\r\n{$valid_hash}\n";
			}
		);

		$this->expectException( ExitException::class );

		try {
			$this->call_validate_hash( $missing, 'https://example.com/wp-cli.phar.sha512' );
		} finally {
			$this->assertStringContainsString( "Couldn't compute sha512 hash for downloaded file.", $this->logger->stderr );
		}
	}
}
