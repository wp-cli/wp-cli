<?php

use WP_CLI\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class WPCLITest extends TestCase {

	public function test_get_php_binary(): void {
		$this->assertSame( WP_CLI\Utils\get_php_binary(), WP_CLI::get_php_binary() );
	}

	public function testErrorToString(): void {
		$this->expectException( 'InvalidArgumentException' );
		$this->expectExceptionMessage( "Unsupported argument type passed to WP_CLI::error_to_string(): 'boolean'" );
		// @phpstan-ignore argument.type
		WP_CLI::error_to_string( true );
	}

	/**
	 * @dataProvider data_print_value
	 * @param mixed $value
	 * @param array<string, mixed> $assoc_args
	 * @param string $expected_contains
	 */
	#[DataProvider( 'data_print_value' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_print_value( $value, $assoc_args, $expected_contains ): void {
		ob_start();
		WP_CLI::print_value( $value, $assoc_args );
		$out = (string) ob_get_clean();

		$this->assertStringContainsString( $expected_contains, $out );
	}

	/**
	 * @return array<string, array{0: mixed, 1: array<string, mixed>, 2: string}>
	 */
	public static function data_print_value(): array {
		return [
			'json format scalar'      => [
				'hello',
				[ 'format' => 'json' ],
				'"hello"' . "\n",
			],
			'json format array'       => [
				[ 'a' => 1 ],
				[ 'format' => 'json' ],
				'{"a":1}' . "\n",
			],
			'yaml format array'       => [
				[ 'a' => 1 ],
				[ 'format' => 'yaml' ],
				"a: 1\n",
			],
			'var_export format array' => [
				[ 'a' => 1 ],
				[ 'format' => 'var_export' ],
				"array (\n  'a' => 1,\n)",
			],
			'plaintext format array'  => [
				[ 'a' => 1 ],
				[ 'format' => 'plaintext' ],
				"array (\n  'a' => 1,\n)",
			],
			'plaintext format scalar' => [
				'hello',
				[ 'format' => 'plaintext' ],
				"hello\n",
			],
			'default format scalar'   => [
				'hello',
				[],
				"hello\n",
			],
			'default format array'    => [
				[ 'a' => 1 ],
				[],
				"array (\n  'a' => 1,\n)",
			],
		];
	}

	public function test_launch_preserves_os_env_when_superglobal_env_is_partial(): void {
		$prev_env    = $_ENV;
		$prev_os_var = getenv( 'WP_CLI_TEST_OS_ENV' );
		putenv( 'WP_CLI_TEST_OS_ENV=from_os' );

		// Simulate variables_order=GPCS where only a single key is populated in $_ENV.
		$_ENV = [
			'WP_CLI_TEST_DOTENV' => 'from_superglobal',
			'WP_CLI_TEST_ARRAY'  => [ 'ignored' ],
		];

		try {
			$php = WP_CLI\Utils\get_php_binary();
			$cmd = WP_CLI\Utils\esc_cmd(
				'%s -r %s',
				$php,
				"echo getenv('WP_CLI_TEST_OS_ENV') . '|' . getenv('WP_CLI_TEST_DOTENV') . '|' . (false === getenv('WP_CLI_TEST_ARRAY') ? 'no_array' : 'has_array');"
			);
			$run = WP_CLI::launch( $cmd, false, true );

			$this->assertSame( 0, $run->return_code );
			$this->assertSame( 'from_os|from_superglobal|no_array', $run->stdout );
		} finally {
			$_ENV = $prev_env;
			putenv( false === $prev_os_var ? 'WP_CLI_TEST_OS_ENV' : "WP_CLI_TEST_OS_ENV={$prev_os_var}" );
		}
	}
}
