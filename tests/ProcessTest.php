<?php

use WP_CLI\Process;
use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;
use PHPUnit\Framework\Attributes\DataProvider;

class ProcessTest extends TestCase {

	/**
	 * @dataProvider data_process_env
	 * @param string $cmd_prefix
	 * @param array<string, string>|null $env
	 * @param array<int, string> $expected_env_vars
	 * @param string $expected_out
	 */
	#[DataProvider( 'data_process_env' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_process_env( $cmd_prefix, $env, $expected_env_vars, $expected_out ): void {
		$code = vsprintf( str_repeat( 'echo getenv( \'%s\' );', count( $expected_env_vars ) ), $expected_env_vars );
		if ( '' === $code ) {
			$code = ';';
		}

		$cmd         = $cmd_prefix . ' ' . escapeshellarg( Utils\get_php_binary() ) . ' -r ' . escapeshellarg( $code );
		$process_run = Process::create( $cmd, null /*cwd*/, $env )->run();

		$this->assertSame( 0, $process_run->return_code, $process_run->stderr );
		$this->assertSame( '', $process_run->stderr );
		$this->assertSame( $expected_out, $process_run->stdout );
	}

	public static function data_process_env(): array {
		return [
			[ '', [], [], '' ],
			[ 'ENV=blah', null, [ 'ENV' ], 'blah' ],
			[ 'ENV=blah', [], [ 'ENV' ], 'blah' ],
			[ 'ENV="blah blah"', [], [ 'ENV' ], 'blah blah' ],
			[ 'ENV_1="blah1 blah1" ENV_2="blah2" ENV_3=blah3', [ 'ENV' => 'in' ], [ 'ENV', 'ENV_1', 'ENV_2', 'ENV_3' ], 'inblah1 blah1blah2blah3' ],
			[ 'ENV=blah', [ 'ENV_1' => 'in1', 'ENV_2' => 'in2' ], [ 'ENV_1', 'ENV_2', 'ENV' ], 'in1in2blah' ],
		];
	}

	public function test_create_inherits_parent_environment_by_default(): void {
		$var_name = 'WP_CLI_TEST_INHERITED_ENV';
		putenv( "{$var_name}=inherited-value" );

		try {
			$cmd         = escapeshellarg( Utils\get_php_binary() ) . ' -r ' . escapeshellarg( "echo getenv( '{$var_name}' );" );
			$process_run = Process::create( $cmd )->run();

			$this->assertSame( 0, $process_run->return_code, $process_run->stderr );
			$this->assertSame( '', $process_run->stderr );
			$this->assertSame( 'inherited-value', $process_run->stdout );
		} finally {
			putenv( $var_name );
		}
	}

	public function test_create_with_empty_env_does_not_inherit_parent_environment(): void {
		$var_name = 'WP_CLI_TEST_ISOLATED_ENV';
		putenv( "{$var_name}=secret-value" );

		try {
			$cmd         = escapeshellarg( Utils\get_php_binary() ) . ' -r ' . escapeshellarg( "echo (string) getenv( '{$var_name}' );" );
			$process_run = Process::create( $cmd, null, [] )->run();

			$this->assertSame( 0, $process_run->return_code, $process_run->stderr );
			$this->assertSame( '', $process_run->stderr );
			$this->assertSame( '', $process_run->stdout );
		} finally {
			putenv( $var_name );
		}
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
