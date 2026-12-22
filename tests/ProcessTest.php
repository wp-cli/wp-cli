<?php

use WP_CLI\Process;
use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;
use PHPUnit\Framework\Attributes\DataProvider;

class ProcessTest extends TestCase {

	public function test_windows_capture_normalizes_both_streams_and_preserves_exit_status(): void {
		$code = "fwrite( STDOUT, 'out' . chr( 13 ) . chr( 10 ) ); fwrite( STDERR, 'err' . chr( 13 ) . chr( 10 ) ); exit( 7 );";

		// On POSIX, put the shell built-in first so Windows path conversion leaves PHP_BINARY intact.
		$prefix     = '/' === DIRECTORY_SEPARATOR ? 'exec ' : '';
		$cmd        = $prefix . escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code );
		$is_windows = getenv( 'WP_CLI_TEST_IS_WINDOWS' );
		putenv( 'WP_CLI_TEST_IS_WINDOWS=1' );
		try {
			$result = Process::create( $cmd, null, null )->run();
		} finally {
			putenv( false === $is_windows ? 'WP_CLI_TEST_IS_WINDOWS' : "WP_CLI_TEST_IS_WINDOWS=$is_windows" );
		}

		$this->assertSame( "out\n", $result->stdout );
		$this->assertSame( "err\n", $result->stderr );
		$this->assertSame( 7, $result->return_code );
	}

	public function test_finish_capture_reads_spooled_stderr_after_stdout_closes(): void {
		// Exercise the Windows descriptor choice without changing how the child is launched.
		$is_windows = getenv( 'WP_CLI_TEST_IS_WINDOWS' );
		putenv( 'WP_CLI_TEST_IS_WINDOWS=1' );
		try {
			// @phpstan-ignore staticMethod.internal (Exercise the internal descriptor selection directly.)
			$error = Process::stderr_descriptor();
		} finally {
			putenv( false === $is_windows ? 'WP_CLI_TEST_IS_WINDOWS' : "WP_CLI_TEST_IS_WINDOWS=$is_windows" );
		}

		$this->assertIsResource( $error );

		$code  = "echo 'out'; fclose( STDOUT ); usleep( 200000 ); fwrite( STDERR, 'late' ); exit( 7 );";
		$cmd   = escapeshellarg( Utils\get_php_binary() ) . ' -r ' . escapeshellarg( $code );
		$pipes = [];
		$proc  = Utils\proc_open_compat( $cmd, [ 1 => [ 'pipe', 'w' ], 2 => $error ], $pipes );
		$this->assertIsResource( $proc );

		// @phpstan-ignore staticMethod.internal (Exercise the internal spool lifecycle directly.)
		$result = Process::finish_capture( $proc, $pipes, $error );

		$this->assertSame( [ 'out', 'late', 7 ], $result );
		$this->assertFalse( is_resource( $error ) );
		$this->assertFalse( is_resource( $pipes[1] ) );
	}

	/**
	 * @dataProvider data_process_env
	 * @param string $cmd_prefix
	 * @param array<string, string> $env
	 * @param array<int, string> $expected_env_vars
	 * @param string $expected_out
	 */
	#[DataProvider( 'data_process_env' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_process_env( $cmd_prefix, $env, $expected_env_vars, $expected_out ): void {
		$code = vsprintf( str_repeat( 'echo getenv( \'%s\' );', count( $expected_env_vars ) ), $expected_env_vars );

		$cmd         = $cmd_prefix . ' ' . escapeshellarg( Utils\get_php_binary() ) . ' -r ' . escapeshellarg( $code );
		$process_run = Process::create( $cmd, null /*cwd*/, $env )->run();

		$this->assertSame( $process_run->stdout, $expected_out );
	}

	public static function data_process_env(): array {
		return [
			[ '', [], [], '' ],
			[ 'ENV=blah', [], [ 'ENV' ], 'blah' ],
			[ 'ENV="blah blah"', [], [ 'ENV' ], 'blah blah' ],
			[ 'ENV_1="blah1 blah1" ENV_2="blah2" ENV_3=blah3', [ 'ENV' => 'in' ], [ 'ENV', 'ENV_1', 'ENV_2', 'ENV_3' ], 'inblah1 blah1blah2blah3' ],
			[ 'ENV=blah', [ 'ENV_1' => 'in1', 'ENV_2' => 'in2' ], [ 'ENV_1', 'ENV_2', 'ENV' ], 'in1in2blah' ],
		];
	}

	public function test_large_stderr_does_not_deadlock(): void {
		$code        = "fwrite( STDERR, str_repeat( 'E', 200000 ) ); fwrite( STDOUT, str_repeat( 'O', 200000 ) );";
		$cmd         = escapeshellarg( Utils\get_php_binary() ) . ' -r ' . escapeshellarg( $code );
		$process_run = Process::create( $cmd, null, null )->run();

		$this->assertSame( 0, $process_run->return_code );
		$this->assertSame( 200000, strlen( $process_run->stdout ) );
		$this->assertSame( 200000, strlen( $process_run->stderr ) );
	}

	/**
	 * @dataProvider data_requests_deprecation_messages
	 */
	#[DataProvider( 'data_requests_deprecation_messages' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_run_check_stderr_handles_leading_newline( string $message ): void {
		$code        = "fwrite( STDERR, chr( 10 ) . '{$message}' . chr( 10 ) );";
		$cmd         = escapeshellarg( Utils\get_php_binary() ) . ' -r ' . escapeshellarg( $code );
		$process_run = Process::create( $cmd, null, null )->run_check_stderr();

		$this->assertSame( 0, $process_run->return_code );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function data_requests_deprecation_messages(): array {
		return [
			'Requests 2.0.6+'      => [ 'The PSR-0 `Requests_...` class names in the Requests library are deprecated.' ],
			'Requests 2.0.0-2.0.5' => [ 'The PSR-0 `Requests_...` class names in the Request library are deprecated.' ],
		];
	}

	public function test_read_pipes_falls_back_when_stream_functions_disabled(): void {
		$bootstrap = __DIR__ . '/bootstrap.php';
		$php_bin   = Utils\get_php_binary();
		$child     = "fwrite( STDOUT, 'out' ); fwrite( STDERR, 'err' );";
		$child_cmd = escapeshellarg( $php_bin ) . ' -r ' . escapeshellarg( $child );
		$inner     = sprintf(
			"require_once base64_decode( '%s' ); \$run = WP_CLI\\Process::create( base64_decode( '%s' ), null, null )->run(); echo json_encode( [ \$run->return_code, \$run->stdout, \$run->stderr ] );",
			base64_encode( $bootstrap ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			base64_encode( $child_cmd ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);

		$cmd         = escapeshellarg( $php_bin ) . ' -d disable_functions=stream_select,stream_set_blocking -r ' . escapeshellarg( $inner );
		$process_run = Process::create( $cmd, null, null )->run();

		$this->assertSame( 0, $process_run->return_code, $process_run->stderr );
		$this->assertSame( '[0,"out","err"]', $process_run->stdout );
	}
}
