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

	/**
	 * @dataProvider data_launch_self_passes_on_trust_project_config
	 * @param array<bool|string>|null $trust    Runtime `trust-project-config` values, or null when not passed.
	 * @param list<string>            $expected Arguments the launched process receives.
	 * @param string                  $command  Command passed to launch_self().
	 */
	#[DataProvider( 'data_launch_self_passes_on_trust_project_config' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_launch_self_passes_on_trust_project_config( $trust, $expected, $command = 'cli' ): void {
		if ( WP_CLI\Utils\is_windows() ) {
			$this->markTestSkipped( 'launch_self() sets WP_CLI_CONFIG_PATH with POSIX shell syntax.' );
		}

		$runner = WP_CLI::get_runner();

		$runtime_config = new ReflectionProperty( $runner, 'runtime_config' );
		$config         = new ReflectionProperty( $runner, 'config' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$runtime_config->setAccessible( true );
			// @phpstan-ignore method.deprecated
			$config->setAccessible( true );
		}

		$prev_runtime_config = $runtime_config->getValue( $runner );
		$prev_config         = $config->getValue( $runner );
		$prev_argv           = $GLOBALS['argv'];

		// The launched script prints the arguments it receives.
		$script = tempnam( sys_get_temp_dir(), 'wp-cli-launch-self-' );
		$this->assertIsString( $script );
		file_put_contents( $script, '<?php echo json_encode( array_slice( $argv, 1 ) );' );

		try {
			$runtime_config->setValue( $runner, null === $trust ? [] : [ 'trust-project-config' => $trust ] );
			$config->setValue(
				$runner,
				array_merge(
					(array) $prev_config,
					[
						'path'       => null,
						'url'        => null,
						'user'       => null,
						'allow-root' => false,
					]
				)
			);
			$argv            = (array) $prev_argv;
			$argv[0]         = $script;
			$GLOBALS['argv'] = $argv;

			$run = WP_CLI::launch_self( $command, [ 'version' ], [], false, true );

			$this->assertSame( 0, $run->return_code );
			$this->assertSame( $expected, json_decode( $run->stdout, true ) );
		} finally {
			$runtime_config->setValue( $runner, $prev_runtime_config );
			$config->setValue( $runner, $prev_config );
			$GLOBALS['argv'] = $prev_argv;
			unlink( $script );
		}
	}

	/**
	 * @return array<string, array{0: array<bool|string>|null, 1: list<string>, 2?: string}>
	 */
	public static function data_launch_self_passes_on_trust_project_config(): array {
		return [
			'not set'          => [ null, [ 'cli', 'version' ] ],
			'trusted'          => [ [ true ], [ '--trust-project-config', 'cli', 'version' ] ],
			'not trusted'      => [ [ false ], [ '--no-trust-project-config', 'cli', 'version' ] ],
			'path'             => [ [ '/srv/site' ], [ '--trust-project-config=/srv/site', 'cli', 'version' ] ],
			'several paths'    => [ [ '/srv/a', '/srv/b' ], [ '--trust-project-config=/srv/a', '--trust-project-config=/srv/b', 'cli', 'version' ] ],
			'path with spaces' => [ [ '/srv/my site' ], [ '--trust-project-config=/srv/my site', 'cli', 'version' ] ],
			'alias'            => [ [ true ], [ '@site', '--trust-project-config', 'cli', 'version' ], '@site cli' ],
			'alias, not set'   => [ null, [ '@site', 'cli', 'version' ], '@site cli' ],
		];
	}
}
