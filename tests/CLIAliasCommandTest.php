<?php

use Mustangostang\Spyc;
use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;

class CLIAliasCommandTest extends TestCase {

	/**
	 * @var \WP_CLI\Loggers\Base
	 */
	private $prev_logger;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once WP_CLI_ROOT . '/php/commands/src/CLI_Alias_Command.php';
	}

	public function set_up(): void {
		parent::set_up();

		$this->prev_logger = WP_CLI::get_logger();
		WP_CLI::set_logger( new WP_CLI\Loggers\Execution() );
	}

	public function tear_down(): void {
		WP_CLI::set_logger( $this->prev_logger );

		parent::tear_down();
	}

	/**
	 * Invoke the private find_alias_key() helper via reflection.
	 *
	 * @param array<string, mixed> $yaml_data Parsed YAML configuration.
	 * @param string               $alias     Alias name (with or without @).
	 * @return string|null
	 */
	private function call_find_alias_key( array $yaml_data, string $alias ): ?string {
		$command = new CLI_Alias_Command();
		$method  = new \ReflectionMethod( $command, 'find_alias_key' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		/** @var string|null $result */
		$result = $method->invoke( $command, $yaml_data, $alias );

		return $result;
	}

	/**
	 * Invoke the private process_aliases() helper via reflection.
	 *
	 * @param array<string, mixed> $aliases     Aliases configuration data.
	 * @param string               $alias       Alias name.
	 * @param string               $config_path Path to output YAML file.
	 * @param string               $operation   Operation label.
	 * @return void
	 */
	private function call_process_aliases( array $aliases, string $alias, string $config_path, string $operation = 'Updated' ): void {
		$command = new CLI_Alias_Command();
		$method  = new \ReflectionMethod( $command, 'process_aliases' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		$method->invoke( $command, $aliases, $alias, $config_path, $operation );
	}

	/**
	 * Invoke the private build_aliases() helper for a new group, via reflection.
	 *
	 * @param string $grouping Value of the --grouping argument.
	 * @return array<string, mixed>
	 */
	private function call_build_group( string $grouping ): array {
		$command = new CLI_Alias_Command();
		$method  = new \ReflectionMethod( $command, 'build_aliases' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		/** @var array<string, mixed> $result */
		$result = $method->invoke( $command, [], '@group', [ 'grouping' => $grouping ], true, $grouping );

		return $result;
	}

	public function test_grouping_trims_alias_names_and_drops_empty_entries(): void {
		$this->assertSame(
			[ 'aliases' => [ 'group' => [ 'foo', 'bar', 'baz' ] ] ],
			$this->call_build_group( ' @foo, @bar ,baz,, ' )
		);
	}

	public function test_grouping_without_alias_names_is_an_error(): void {
		$capture_exit = new \ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$capture_exit->setAccessible( true );
		}
		$previous = $capture_exit->getValue();
		$capture_exit->setValue( null, true );

		/** @var \WP_CLI\Loggers\Execution $logger */
		$logger = WP_CLI::get_logger();

		try {
			$this->call_build_group( ' , ' );
			$this->fail( 'Expected an error for --grouping without alias names.' );
		} catch ( \WP_CLI\ExitException $e ) {
			$this->assertStringContainsString( 'Error: No alias names found in --grouping.', $logger->stderr );
		} finally {
			$capture_exit->setValue( null, $previous );
		}
	}

	public function test_find_alias_key_prefers_last_definition_in_file_order(): void {
		$legacy_then_modern = [
			'@prod'   => [ 'ssh' => 'legacy@host:/srv/wp' ],
			'aliases' => [
				'prod' => [ 'ssh' => 'modern@host:/srv/wp' ],
			],
		];

		$this->assertSame( 'prod', $this->call_find_alias_key( $legacy_then_modern, '@prod' ) );
		$this->assertSame( 'prod', $this->call_find_alias_key( $legacy_then_modern, 'prod' ) );

		$modern_then_legacy = [
			'aliases' => [
				'prod' => [ 'ssh' => 'modern@host:/srv/wp' ],
			],
			'@prod'   => [ 'ssh' => 'legacy@host:/srv/wp' ],
		];

		$this->assertSame( '@prod', $this->call_find_alias_key( $modern_then_legacy, '@prod' ) );
		$this->assertSame( '@prod', $this->call_find_alias_key( $modern_then_legacy, 'prod' ) );
	}

	public function test_find_alias_key_ignores_non_array_definitions(): void {
		$scalar_in_modern = [
			'@prod'   => [
				'ssh'  => 'legacy@host:/srv/wp',
				'path' => '/srv/wp',
			],
			'aliases' => [
				'prod' => false,
			],
		];

		$this->assertSame( '@prod', $this->call_find_alias_key( $scalar_in_modern, '@prod' ) );

		$scalar_in_legacy = [
			'aliases' => [
				'prod' => [ 'ssh' => 'modern@host:/srv/wp' ],
			],
			'@prod'   => false,
		];

		$this->assertSame( 'prod', $this->call_find_alias_key( $scalar_in_legacy, '@prod' ) );

		$scalar_only = [
			'@prod'   => 'invalid',
			'aliases' => [
				'prod' => false,
			],
		];

		$this->assertNull( $this->call_find_alias_key( $scalar_only, '@prod' ) );
	}

	public function test_process_aliases_preserves_non_alias_config_numeric_keys_and_group_order(): void {
		$temp_file = Utils\get_temp_dir() . 'wp-cli-alias-test-' . uniqid( '', true ) . '.yml';

		try {
			$data = [
				'core download' => [ 'locale' => 'de_DE' ],
				'aliases'       => [
					'both' => [ '123', 'prod' ],
					'123'  => [ 'path' => '/srv/123' ],
				],
				'@prod'         => [ 'path' => '/srv/prod' ],
			];

			$this->call_process_aliases( $data, '@prod', $temp_file );

			$parsed = Spyc::YAMLLoad( $temp_file );
			$this->assertIsArray( $parsed );
			$this->assertSame( [ 'locale' => 'de_DE' ], $parsed['core download'] );
			$this->assertArrayHasKey( 'aliases', $parsed );
			$this->assertIsArray( $parsed['aliases'] );

			// Simple aliases (including numeric names) must precede group aliases.
			$keys = array_keys( $parsed['aliases'] );
			$this->assertSame( [ 123, 'prod', 'both' ], $keys );
		} finally {
			if ( file_exists( $temp_file ) ) {
				unlink( $temp_file );
			}
		}
	}

	public function test_process_aliases_ignores_scalar_entries(): void {
		$temp_file = Utils\get_temp_dir() . 'wp-cli-alias-scalar-test-' . uniqid( '', true ) . '.yml';

		try {
			$data = [
				'aliases' => [
					'prod'  => [ 'path' => '/srv/prod' ],
					'other' => false,
				],
				'@prod'   => false,
				'@other'  => [ 'path' => '/srv/other' ],
			];

			$this->call_process_aliases( $data, '@prod', $temp_file );

			$parsed = Spyc::YAMLLoad( $temp_file );
			$this->assertIsArray( $parsed );
			$this->assertArrayHasKey( 'aliases', $parsed );
			$this->assertIsArray( $parsed['aliases'] );
			$this->assertSame( [ 'path' => '/srv/prod' ], $parsed['aliases']['prod'] );
			$this->assertSame( [ 'path' => '/srv/other' ], $parsed['aliases']['other'] );
		} finally {
			if ( file_exists( $temp_file ) ) {
				unlink( $temp_file );
			}
		}
	}
}
