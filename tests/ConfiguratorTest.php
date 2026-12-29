<?php

use PHPUnit\Framework\Attributes\DataProvider;
use WP_CLI\Configurator;
use WP_CLI\Loggers;
use WP_CLI\Path;
use WP_CLI\Tests\TestCase;

class ConfiguratorTest extends TestCase {

	public function testExtractAssoc(): void {
		$args = Configurator::extract_assoc( [ 'foo', '--bar', '--baz=text' ] );

		$this->assertCount( 1, $args[0] );
		$this->assertCount( 2, $args[1] );

		$this->assertSame( 'foo', $args[0][0] );

		$this->assertSame( 'bar', $args[1][0][0] );
		$this->assertTrue( $args[1][0][1] );

		$this->assertSame( 'baz', $args[1][1][0] );
		$this->assertSame( 'text', $args[1][1][1] );
	}

	public function testExtractAssocNoValue(): void {
		$args = Configurator::extract_assoc( [ 'foo', '--bar=', '--baz=text' ] );

		$this->assertCount( 1, $args[0] );
		$this->assertCount( 2, $args[1] );

		$this->assertSame( 'foo', $args[0][0] );

		$this->assertSame( 'bar', $args[1][0][0] );
		$this->assertSame( '', $args[1][0][1] );

		$this->assertSame( 'baz', $args[1][1][0] );
		$this->assertSame( 'text', $args[1][1][1] );
	}

	public function testExtractAssocGlobalLocal(): void {
		$args = Configurator::extract_assoc( [ '--url=foo.dev', '--path=wp', 'foo', '--bar=', '--baz=text', '--url=bar.dev' ] );

		$this->assertCount( 1, $args[0] );
		$this->assertCount( 5, $args[1] );
		$this->assertCount( 2, $args[2] );
		$this->assertCount( 3, $args[3] );

		$this->assertSame( 'url', $args[2][0][0] );
		$this->assertSame( 'foo.dev', $args[2][0][1] );
		$this->assertSame( 'url', $args[3][2][0] );
		$this->assertSame( 'bar.dev', $args[3][2][1] );
	}

	public function testExtractAssocDoubleDashInValue(): void {
		$args = Configurator::extract_assoc( [ '--test=text--text' ] );

		$this->assertCount( 0, $args[0] );
		$this->assertCount( 1, $args[1] );

		$this->assertSame( 'test', $args[1][0][0] );
		$this->assertSame( 'text--text', $args[1][0][1] );
	}

	public function testExtractAssocDoubleDashDelimiter(): void {
		// Arguments after `--` should be treated as positional.
		$args = Configurator::extract_assoc( [ 'foo', '--bar', '--', '--baz=text' ] );

		$this->assertCount( 2, $args[0] );
		$this->assertCount( 1, $args[1] );

		$this->assertSame( 'foo', $args[0][0] );
		$this->assertSame( '--baz=text', $args[0][1] );

		$this->assertSame( 'bar', $args[1][0][0] );
		$this->assertTrue( $args[1][0][1] );
	}

	public function testExtractAssocDoubleDashDelimiterWithGlobalAssoc(): void {
		// Global assoc args before `--` should still be captured.
		$args = Configurator::extract_assoc( [ '--url=foo.dev', 'command', '--', '--require=/blah' ] );

		$this->assertCount( 2, $args[0] );
		$this->assertCount( 1, $args[1] );
		$this->assertCount( 1, $args[2] );
		$this->assertCount( 0, $args[3] );

		$this->assertSame( 'command', $args[0][0] );
		$this->assertSame( '--require=/blah', $args[0][1] );

		$this->assertSame( 'url', $args[2][0][0] );
		$this->assertSame( 'foo.dev', $args[2][0][1] );
	}

	public function testExtractAssocDoubleDashDelimiterAtStart(): void {
		// `--` at the beginning should make all following args positional.
		$args = Configurator::extract_assoc( [ '--', 'command', '--option=value' ] );

		$this->assertCount( 2, $args[0] );
		$this->assertCount( 0, $args[1] );
		$this->assertCount( 0, $args[2] );
		$this->assertCount( 0, $args[3] );

		$this->assertSame( 'command', $args[0][0] );
		$this->assertSame( '--option=value', $args[0][1] );
	}

	public function testExtractAssocDoubleDashDelimiterMultipleArgs(): void {
		// Multiple option-like arguments after `--` should all be positional.
		$args = Configurator::extract_assoc( [ 'option', 'get', 'home', '--', '--require=/blah', '--no-color' ] );

		$this->assertCount( 5, $args[0] );
		$this->assertCount( 0, $args[1] );

		$this->assertSame( 'option', $args[0][0] );
		$this->assertSame( 'get', $args[0][1] );
		$this->assertSame( 'home', $args[0][2] );
		$this->assertSame( '--require=/blah', $args[0][3] );
		$this->assertSame( '--no-color', $args[0][4] );
	}

	/**
	 * WP_CLI::get_config does not show warnings for null values.
	 */
	public function testNullGetConfig(): void {
		// Init config so there is a config to check.
		$runner = WP_CLI::get_runner();
		$runner->init_config();

		// Previous.
		$prev_logger = WP_CLI::get_logger();

		$logger = new Loggers\Execution();
		WP_CLI::set_logger( $logger );

		$has_config = WP_CLI::has_config( 'url' );
		$get_config = WP_CLI::get_config( 'url' );

		$this->assertTrue( $has_config, 'has_config() is not true' );
		$this->assertTrue( false === strpos( $logger->stderr, 'Warning' ), 'Logger contains a "Warning"' );
		$this->assertNull( $get_config, 'get_config() is not null' );

		// Restore.
		WP_CLI::set_logger( $prev_logger );
	}

	public function testExtractAssocMultipleValues(): void {
		$args = Configurator::extract_assoc( [ 'list', '--status=active', '--status=parent' ] );

		$this->assertCount( 1, $args[0] );
		$this->assertCount( 2, $args[1] );

		$this->assertSame( 'list', $args[0][0] );

		$this->assertSame( 'status', $args[1][0][0] );
		$this->assertSame( 'active', $args[1][0][1] );

		$this->assertSame( 'status', $args[1][1][0] );
		$this->assertSame( 'parent', $args[1][1][1] );
	}

	public function testParseArgsAggregatesMultipleValues(): void {
		$argv = [ 'list', '--status=active', '--status=parent', '--field=name' ];

		$configurator = new Configurator( __DIR__ . '/../php/config-spec.php' );
		$parsed       = $configurator->parse_args( $argv );

		// Positional arguments should remain unchanged.
		$this->assertSame( [ 'list' ], $parsed[0] );

		// Repeated flags should be aggregated into an array.
		$this->assertArrayHasKey( 'status', $parsed[1] );
		$this->assertSame( [ 'active', 'parent' ], $parsed[1]['status'] );

		// Non-repeating parameters should collapse to their last value.
		$this->assertArrayHasKey( 'field', $parsed[1] );
		$this->assertSame( 'name', $parsed[1]['field'] );
	}

	public function testParseArgsBooleanFlagsUseLastWins(): void {
		$argv  = [ 'command', '--verbose', '--no-verbose', '--verbose' ];
		$argv2 = [ 'command', '--verbose', '--verbose', '--no-verbose' ];

		$configurator = new Configurator( __DIR__ . '/../php/config-spec.php' );
		$parsed       = $configurator->parse_args( $argv );

		// Positional arguments should remain unchanged.
		$this->assertSame( [ 'command' ], $parsed[0] );

		// The last --verbose should win, so verbose should be true.
		$this->assertArrayHasKey( 'verbose', $parsed[1] );
		$this->assertTrue( $parsed[1]['verbose'] );

		$parsed2     = $configurator->parse_args( $argv2 );
		$assoc_args2 = $parsed2[1];

		// The last --no-verbose should win, so verbose should be false.
		$this->assertArrayHasKey( 'verbose', $assoc_args2 );
		$this->assertFalse( $assoc_args2['verbose'] );
	}

	public function testParseArgsStrictModeKeepsUnknownGlobalFlags(): void {
		$original_value = getenv( 'WP_CLI_STRICT_ARGS_MODE' );
		putenv( 'WP_CLI_STRICT_ARGS_MODE=1' );

		try {
			$configurator = new Configurator( __DIR__ . '/../php/config-spec.php' );

			// `--info` and `--version` aren't part of the runtime config spec, but since
			// there's no positional command argument, they're classified as "global" flags.
			// They must still surface in $assoc_args so `Runner::back_compat_conversions()`
			// can turn them into `cli info` / `cli version`, instead of being silently dropped.
			$parsed = $configurator->parse_args( [ '--info' ] );
			$this->assertSame( [], $parsed[0] );
			$this->assertArrayHasKey( 'info', $parsed[1] );
			$this->assertTrue( $parsed[1]['info'] );

			// A known runtime config key (e.g. `--url`) should still be routed to
			// runtime_config, not $assoc_args, preserving strict mode's original behavior.
			$parsed_url = $configurator->parse_args( [ '--url=foo.dev', 'command' ] );
			$this->assertArrayNotHasKey( 'url', $parsed_url[1] );
			$this->assertArrayHasKey( 'url', $parsed_url[2] );
			$this->assertSame( 'foo.dev', $parsed_url[2]['url'] );

			// Repeated unknown global flags should aggregate into an array, same as
			// repeated local flags, instead of the last value silently overwriting the rest.
			$parsed_repeated = $configurator->parse_args( [ '--foo=1', '--foo=2' ] );
			$this->assertArrayHasKey( 'foo', $parsed_repeated[1] );
			$this->assertSame( [ '1', '2' ], $parsed_repeated[1]['foo'] );

			// Repeated boolean global flags should use last-wins behavior.
			$parsed_bool = $configurator->parse_args( [ '--bar', '--no-bar' ] );
			$this->assertArrayHasKey( 'bar', $parsed_bool[1] );
			$this->assertFalse( $parsed_bool[1]['bar'] );
		} finally {
			putenv( false === $original_value ? 'WP_CLI_STRICT_ARGS_MODE' : "WP_CLI_STRICT_ARGS_MODE={$original_value}" );
		}
	}

	public function testMergeYmlSelfInheritRecursionGuard(): void {
		$temp_dir = sys_get_temp_dir();
		$file     = tempnam( $temp_dir, 'wp-cli-test-self-' );
		file_put_contents( $file, "_:\n  inherit: " . basename( $file ) . "\nfoo: bar\n" );

		$configurator = new Configurator( __DIR__ . '/../php/config-spec.php' );
		$configurator->merge_yml( $file );

		[ , $extra_config ] = $configurator->to_array();

		unlink( $file );

		$this->assertEquals( 'bar', $extra_config['foo'] );
	}

	public function testMergeYmlCircularInheritRecursionGuard(): void {
		$temp_dir = sys_get_temp_dir();
		$file1    = tempnam( $temp_dir, 'wp-cli-test-1-' ) . '.yml';
		$file2    = tempnam( $temp_dir, 'wp-cli-test-2-' ) . '.yml';

		file_put_contents( $file1, "_:\n  inherit: " . basename( $file2 ) . "\nfoo: bar\n" );
		file_put_contents( $file2, "_:\n  inherit: " . basename( $file1 ) . "\nfoo: baz\nbaz: qux\n" );

		$configurator = new Configurator( __DIR__ . '/../php/config-spec.php' );
		$configurator->merge_yml( $file1 );

		[ , $extra_config ] = $configurator->to_array();

		unlink( $file1 );
		unlink( $file2 );

		$this->assertEquals( 'bar', $extra_config['foo'] );
		$this->assertEquals( 'qux', $extra_config['baz'] );
	}

	public function testGetEnvRequireFiles(): void {
		$previous = getenv( 'WP_CLI_REQUIRE' );

		try {
			putenv( 'WP_CLI_REQUIRE= /path/to/one.php,,/path/to/two.php ' );
			$this->assertSame( [ '/path/to/one.php', '/path/to/two.php' ], Configurator::get_env_require_files() );

			putenv( 'WP_CLI_REQUIRE=' );
			$this->assertSame( [], Configurator::get_env_require_files() );

			putenv( 'WP_CLI_REQUIRE' );
			$this->assertSame( [], Configurator::get_env_require_files() );
		} finally {
			putenv( false === $previous ? 'WP_CLI_REQUIRE' : "WP_CLI_REQUIRE={$previous}" );
		}
	}

	public function testEnvRequireFilesAreMergedIntoConfig(): void {
		$previous = getenv( 'WP_CLI_REQUIRE' );
		$env_file = (string) tempnam( sys_get_temp_dir(), 'wp-cli-test-env-' );
		$cmd_file = (string) tempnam( sys_get_temp_dir(), 'wp-cli-test-cmd-' );

		try {
			putenv( "WP_CLI_REQUIRE={$env_file}" );

			$configurator = new Configurator( __DIR__ . '/../php/config-spec.php' );
			$configurator->merge_array( [ 'require' => [ $cmd_file ] ] );

			[ $config ] = $configurator->to_array();

			$this->assertSame( [ $env_file, $cmd_file ], $config['require'] );
		} finally {
			putenv( false === $previous ? 'WP_CLI_REQUIRE' : "WP_CLI_REQUIRE={$previous}" );
			unlink( $env_file );
			unlink( $cmd_file );
		}
	}

	public function testMergeYmlDoesNotAbsolutizeNonStringPath(): void {
		$file = (string) tempnam( sys_get_temp_dir(), 'wp-cli-test-path-' );

		try {
			file_put_contents( $file, "path:\n  - foo\n" );

			$configurator = new Configurator( __DIR__ . '/../php/config-spec.php' );
			$configurator->merge_yml( $file );

			[ $config ] = $configurator->to_array();

			$this->assertSame( [ 'foo' ], $config['path'] );

			file_put_contents( $file, "path: 123\n" );

			$numeric_configurator = new Configurator( __DIR__ . '/../php/config-spec.php' );
			$numeric_configurator->merge_yml( $file );

			[ $numeric_config ] = $numeric_configurator->to_array();

			$this->assertSame( dirname( $file ) . DIRECTORY_SEPARATOR . '123', $numeric_config['path'] );

			file_put_contents( $file, "path: -0e1\n" );

			$zero_configurator = new Configurator( __DIR__ . '/../php/config-spec.php' );
			$zero_configurator->merge_yml( $file );

			[ $zero_config ] = $zero_configurator->to_array();

			$this->assertSame( -0.0, $zero_config['path'] );
		} finally {
			unlink( $file );
		}
	}

	/**
	 * @dataProvider dataMergeYmlExpandsRequireGlobsRelativeToConfigFile
	 *
	 * @param string        $yml      Content of the config file.
	 * @param array<string> $expected Expected paths, relative to the config file.
	 */
	#[DataProvider( 'dataMergeYmlExpandsRequireGlobsRelativeToConfigFile' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testMergeYmlExpandsRequireGlobsRelativeToConfigFile( $yml, $expected ): void {
		$dir = Path::normalize( (string) realpath( sys_get_temp_dir() ) ) . '/' . uniqid( 'wp-cli-test-glob-', true );

		mkdir( $dir . '/cmds', 0777, true );
		touch( $dir . '/cmds/one.php' );
		touch( $dir . '/cmds/two.php' );
		file_put_contents( $dir . '/wp-cli.yml', $yml );

		$original_cwd = (string) getcwd();

		try {
			// Load the config file from another directory, and from its own.
			foreach ( [ $original_cwd, $dir ] as $cwd ) {
				chdir( $cwd );
				$expected_cwd = getcwd();

				$configurator = new Configurator( __DIR__ . '/../php/config-spec.php' );
				$configurator->merge_yml( $dir . '/wp-cli.yml' );

				[ $config ] = $configurator->to_array();

				$this->assertSame(
					array_map(
						static function ( $path ) use ( $dir ) {
							return $dir . '/' . $path;
						},
						$expected
					),
					array_map( [ Path::class, 'normalize' ], $config['require'] )
				);
				$this->assertSame( $expected_cwd, getcwd() );
			}
		} finally {
			chdir( $original_cwd );
			unlink( $dir . '/cmds/one.php' );
			unlink( $dir . '/cmds/two.php' );
			rmdir( $dir . '/cmds' );
			unlink( $dir . '/wp-cli.yml' );
			rmdir( $dir );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: array<string>}>
	 */
	public static function dataMergeYmlExpandsRequireGlobsRelativeToConfigFile(): array {
		return [
			'globs'       => [
				"require:\n  - cmds/two.php\n  - cmds/*.php\n  - missing.php\n  - missing/*.php\n",
				[ 'cmds/two.php', 'cmds/one.php', 'missing.php' ],
			],
			'plain paths' => [
				"require:\n  - cmds/two.php\n  - missing.php\n",
				[ 'cmds/two.php', 'missing.php' ],
			],
		];
	}

	/**
	 * Alias names only allow letters, digits, dots, underscores and hyphens.
	 *
	 * @dataProvider dataAliasRegex
	 *
	 * @param string $alias    Alias name to test.
	 * @param bool   $expected Whether the alias is valid.
	 */
	#[DataProvider( 'dataAliasRegex' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testAliasRegex( $alias, $expected ): void {
		$result = preg_match( '#' . Configurator::ALIAS_REGEX . '#', $alias );
		$this->assertSame( $expected, 1 === $result );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function dataAliasRegex(): array {
		return [
			'letters, digits, dot, underscore and hyphen' => [ '@my-site_2.example', true ],
			'leading digit'                               => [ '@2025', true ],
			'colon'                                       => [ '@foo:bar', false ],
			'double at'                                   => [ '@@', false ],
			'question mark'                               => [ '@prod?', false ],
			'square brackets'                             => [ '@a[1]', false ],
			'caret'                                       => [ '@a^b', false ],
		];
	}

	public function testMergeYmlDoesNotParseMissingPathAsInlineYaml(): void {
		$configurator = new Configurator( __DIR__ . '/../php/config-spec.php' );
		$snapshot     = [];
		$loaded       = $configurator->merge_yml( "/nonexistent\nexec: echo 'PWNED';", null, [], $snapshot );

		[ $config ] = $configurator->to_array();

		$this->assertSame( [], $loaded );
		$this->assertSame( [], $snapshot );
		$this->assertSame( [], $config['exec'] );
	}

	public function testResolveRuntimeTrustConfig(): void {
		$base = sys_get_temp_dir() . '/wp-cli-trust-rt-' . uniqid( '', true );
		mkdir( $base . '/sub', 0777, true );
		mkdir( $base . '/acme,inc', 0777, true );
		$real_base = realpath( $base );
		$this->assertIsString( $real_base );

		$sep = DIRECTORY_SEPARATOR;

		try {
			// Booleans and string boolean spellings stay intact.
			$this->assertSame(
				[ true, false, 'true', 'false', '0', '1', 'yes', 'no' ],
				Configurator::resolve_runtime_trust_config(
					[ true, false, 'true', 'false', '0', '1', 'yes', 'no' ],
					$real_base
				)
			);

			// Relative paths resolve against startup directory and preserve comma-separated lists.
			$this->assertSame(
				[ $real_base, $real_base . $sep . 'sub', 'false' ],
				Configurator::resolve_runtime_trust_config(
					[ '., ./sub, false' ],
					$real_base
				)
			);

			// Quoted paths with commas and doubled quotes are split and re-quoted for round-tripping.
			$resolved_quoted = Configurator::resolve_runtime_trust_config(
				[ '"./acme,inc", "./quote""dir", ./sub' ],
				$real_base
			);
			$this->assertSame(
				[
					'"' . $real_base . $sep . 'acme,inc"',
					'"' . $real_base . $sep . 'quote""dir"',
					$real_base . $sep . 'sub',
				],
				$resolved_quoted
			);
			// Re-parsing through split_trust_setting_list() restores the literal paths.
			$this->assertIsString( $resolved_quoted[0] );
			$this->assertIsString( $resolved_quoted[1] );
			$this->assertSame(
				[ $real_base . $sep . 'acme,inc' ],
				WP_CLI\Utils\split_trust_setting_list( $resolved_quoted[0] )
			);
			$this->assertSame(
				[ $real_base . $sep . 'quote"dir' ],
				WP_CLI\Utils\split_trust_setting_list( $resolved_quoted[1] )
			);

			// Relative path inside a directory whose own name contains a comma gets quoted.
			$this->assertSame(
				[ '"' . $real_base . $sep . 'acme,inc"' ],
				Configurator::resolve_runtime_trust_config( [ '.' ], $real_base . $sep . 'acme,inc' )
			);

			// Nested arrays are flattened while keeping semantics; empty/malformed values are dropped.
			$this->assertSame(
				[ true, $real_base . $sep . 'sub' ],
				Configurator::resolve_runtime_trust_config(
					[ [ true ], '', '   ', '"unterminated,path', './sub' ],
					$real_base
				)
			);

			// Missing startup directory drops relative entries (fail closed) but keeps booleans and absolute paths.
			$this->assertSame(
				[ true, false, $real_base ],
				Configurator::resolve_runtime_trust_config(
					[ true, '.', './sub', false, $real_base ],
					false
				)
			);

			if ( ! WP_CLI\Utils\is_windows() ) {
				$this->assertSame(
					[ '/' ],
					Configurator::resolve_runtime_trust_config( [ '.' ], '/' )
				);
			}
		} finally {
			rmdir( $base . '/acme,inc' );
			rmdir( $base . '/sub' );
			rmdir( $base );
		}
	}
}
