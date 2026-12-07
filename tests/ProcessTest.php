<?php

use WP_CLI\Process;
use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;
use PHPUnit\Framework\Attributes\DataProvider;

class ProcessTest extends TestCase {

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

	public function test_run_check_stderr_handles_leading_newline(): void {
		$code        = "fwrite( STDERR, chr( 10 ) . 'The PSR-0 `Requests_...` class names in the Request library are deprecated.' . chr( 10 ) );";
		$cmd         = escapeshellarg( Utils\get_php_binary() ) . ' -r ' . escapeshellarg( $code );
		$process_run = Process::create( $cmd, null, null )->run_check_stderr();

		$this->assertSame( 0, $process_run->return_code );
	}
}
