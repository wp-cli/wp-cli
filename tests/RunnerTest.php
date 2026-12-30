<?php

namespace WP_CLI\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

use ReflectionClass;
use ReflectionProperty;
use WP_CLI\Runner;

/**
 * Tests for the WP_CLI\Runner class.
 */
final class RunnerTest extends TestCase {

	/**
	 * @dataProvider dataSafeParsePath
	 * @param string $expression
	 * @param string|false $expected
	 */
	#[DataProvider( 'dataSafeParsePath' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testSafeParsePath( string $expression, $expected ): void {
		$runner = new ReflectionClass( Runner::class );
		$method = $runner->getMethod( 'safe_parse_path' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		$this->assertSame( $expected, $method->invoke( null, $expression ) );
	}

	public static function dataSafeParsePath(): array {
		return [
			// Simple single-quoted relative paths.
			[ "'./foo'", './foo' ],
			[ "  './foo'  ", './foo' ],

			// Simple double-quoted paths.
			[ '"./foo"', './foo' ],
			[ '"/absolute/path"', '/absolute/path' ],

			// String concatenation.
			[ "'/base' . '/sub'", '/base/sub' ],
			[ "'/base' . '/sub' . '/deep'", '/base/sub/deep' ],

			// dirname() with a single-quoted string.
			[ "dirname('/path/to/index.php') . '/wp'", '/path/to/wp' ],
			[ "dirname( '/path/to/index.php' ) . '/wp'", '/path/to/wp' ],

			// dirname() with a double-quoted string.
			[ 'dirname("/path/to/index.php") . "/wp"', '/path/to/wp' ],

			// Nested dirname().
			[ "dirname(dirname('/path/to/index.php')) . '/wp'", '/path/wp' ],

			// dirname() with a number of levels.
			[ "dirname( '/path/to/sub', 2 ) . '/wp'", '/path/wp' ],
			[ "dirname('/path/to/sub',2) . '/wp'", '/path/wp' ],
			[ "dirname( '/path/to/sub' , 1 ) . '/wp'", '/path/to/wp' ],
			[ "dirname( dirname( '/a/b/c/d', 2 ) ) . '/wp'", '/a/wp' ],
			[ "dirname( '/path/to/sub', 0 ) . '/wp'", false ],
			[ "dirname( '/path/to/sub', LEVELS ) . '/wp'", false ],
			[ "dirname( '/path/to/sub', 2, 3 ) . '/wp'", false ],

			// Single-quoted escape sequences.
			[ "'foo\\'s'", "foo's" ],
			[ "'back\\\\slash'", 'back\\slash' ],

			// Double-quoted escape sequences.
			[ '"tab\\there"', "tab\there" ],

			// Malicious / unsupported expressions must return false.
			[ 'system("id")', false ],
			[ 'SOME_CONSTANT', false ],
			[ "'path' + '/foo'", false ],
			[ '', false ],
		];
	}

	/**
	 * @dataProvider dataGenerateSshCommandValidation
	 * @param array<string, mixed> $bits
	 */
	#[DataProvider( 'dataGenerateSshCommandValidation' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testGenerateSshCommandValidation( array $bits, string $expected_error ): void {
		$class_wp_cli_capture_exit = new ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$class_wp_cli_capture_exit->setAccessible( true );
		}
		$prev_capture_exit = $class_wp_cli_capture_exit->getValue();
		$class_wp_cli_capture_exit->setValue( null, true );

		$prev_logger = \WP_CLI::get_logger();
		$logger      = new \WP_CLI\Loggers\Execution();
		\WP_CLI::set_logger( $logger );

		try {
			$runner_class = new ReflectionClass( Runner::class );
			$runner       = $runner_class->newInstanceWithoutConstructor();
			$method       = $runner_class->getMethod( 'generate_ssh_command' );
			if ( PHP_VERSION_ID < 80100 ) {
				// @phpstan-ignore method.deprecated
				$method->setAccessible( true );
			}

			$method->invoke( $runner, $bits, 'wp status' );
			$this->fail( 'Should have thrown ExitException' );
		} catch ( \WP_CLI\ExitException $e ) {
			$this->assertStringContainsString( $expected_error, $logger->stderr );
		} finally {
			$class_wp_cli_capture_exit->setValue( null, $prev_capture_exit );
			\WP_CLI::set_logger( $prev_logger );
		}
	}

	public static function dataGenerateSshCommandValidation(): array {
		return [
			[ [ 'host' => '-oProxyCommand=id' ], 'Invalid SSH host: value cannot start with a hyphen.' ],
			[
				[
					'user' => '-oProxyCommand=id',
					'host' => 'example.com',
				],
				'Invalid SSH user: value cannot start with a hyphen.',
			],
			[
				[
					'host' => 'example.com',
					'key'  => '-oProxyCommand=id',
				],
				'Invalid SSH key: value cannot start with a hyphen.',
			],
			[
				[
					'host'      => 'example.com',
					'proxyjump' => '-oProxyCommand=id',
				],
				'Invalid SSH proxyjump: value cannot start with a hyphen.',
			],
			[
				[
					'host'       => 'example.com',
					'ssh_config' => '-oProxyCommand=id',
				],
				'Invalid SSH ssh_config: value cannot start with a hyphen.',
			],
			[
				[ 'host' => [ 'example.com' ] ],
				'Invalid SSH host: value must be a string.',
			],
			[
				[
					'host' => 'example.com',
					'key'  => [ 'identityfile.key' ],
				],
				'Invalid SSH key: value must be a string.',
			],
		];
	}

	public function testGenerateSshCommandValidHost(): void {
		$runner_class = new ReflectionClass( Runner::class );
		$runner       = $runner_class->newInstanceWithoutConstructor();
		$method       = $runner_class->getMethod( 'generate_ssh_command' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		$command = $method->invoke( $runner, [ 'host' => 'example.com' ], 'wp status' );
		$this->assertIsString( $command );
		$this->assertStringContainsString( 'example.com', $command );
	}

	public function testGenerateSshCommandSkipsDockerComposeProbeForNonComposeSchemes(): void {
		$runner_class = new ReflectionClass( Runner::class );
		$runner       = $runner_class->newInstanceWithoutConstructor();
		$method       = $runner_class->getMethod( 'generate_ssh_command' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		$prev_log_run_times             = \WP_CLI\Process::$log_run_times;
		$prev_run_times                 = \WP_CLI\Process::$run_times;
		\WP_CLI\Process::$log_run_times = true;
		\WP_CLI\Process::$run_times     = [];

		try {
			foreach ( [ null, 'ssh', 'vagrant', 'docker' ] as $scheme ) {
				$bits = [ 'host' => 'example.com' ];
				if ( null !== $scheme ) {
					$bits['scheme'] = $scheme;
				}
				$method->invoke( $runner, $bits, 'wp status' );
			}

			$this->assertSame( [], \WP_CLI\Process::$run_times, 'generate_ssh_command() should not spawn subprocesses for non-docker-compose schemes.' );
		} finally {
			\WP_CLI\Process::$log_run_times = $prev_log_run_times;
			\WP_CLI\Process::$run_times     = $prev_run_times;
		}
	}

	/**
	 * @dataProvider dataDockerCommandWithPipedStdin
	 *
	 * @param string                $ssh      Value of the `--ssh` argument.
	 * @param string                $expected Start of the expected command.
	 * @param array<string, string> $env_vars Optional. Environment variables to set.
	 */
	#[DataProvider( 'dataDockerCommandWithPipedStdin' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testDockerCommandWithPipedStdin( string $ssh, string $expected, array $env_vars = [] ): void {
		if ( PHP_VERSION_ID < 80000 || 'Windows' === PHP_OS_FAMILY || ! function_exists( 'posix_isatty' ) ) {
			$this->markTestSkipped( 'Pseudo-terminals are not available.' );
		}

		// PHP may support pseudo-terminals when the system doesn't, for example in a sandbox.
		$process = @proc_open( 'true', [ 1 => [ 'pty' ] ], $pipes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_resource( $process ) ) {
			$this->markTestSkipped( 'Pseudo-terminals are not available.' );
		}
		fclose( $pipes[1] );
		proc_close( $process );

		$dir = sys_get_temp_dir() . '/' . uniqid( 'wp-cli-test-docker-', true );
		mkdir( $dir );
		file_put_contents( $dir . '/docker', "#!/bin/sh\necho ok\n" );
		touch( $dir . '/stderr' );
		chmod( $dir . '/docker', 0755 );

		$env = getenv();
		unset(
			$env['WP_CLI_DOCKER_NO_TTY'],
			$env['WP_CLI_DOCKER_NO_INTERACTIVE'],
			$env['WP_CLI_STRICT_ARGS_MODE'],
			$env['WP_CLI_SSH_BINARY'],
			$env['WP_CLI_SSH_PRE_CMD']
		);
		$env['PATH']               = $dir . PATH_SEPARATOR . getenv( 'PATH' );
		$env['WP_CLI_CONFIG_PATH'] = '/dev/null';
		$env                       = array_merge( $env, $env_vars );

		try {
			// STDIN is a pipe and STDOUT is a terminal, as in `wp db import - < dump.sql`.
			$process = proc_open(
				sprintf(
					'%s %s --debug --ssh=%s --version',
					escapeshellarg( PHP_BINARY ),
					escapeshellarg( dirname( __DIR__ ) . '/php/boot-fs.php' ),
					escapeshellarg( $ssh )
				),
				[ [ 'pipe', 'r' ], [ 'pty' ], [ 'file', $dir . '/stderr', 'w' ] ],
				$pipes,
				$dir,
				$env
			);
			$this->assertIsResource( $process );

			fclose( $pipes[0] );
			// Linux reports an I/O error at the end of the output of a pseudo-terminal.
			@stream_get_contents( $pipes[1] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			fclose( $pipes[1] );
			proc_close( $process );

			$stderr = (string) file_get_contents( $dir . '/stderr' );
		} finally {
			unlink( $dir . '/docker' );
			unlink( $dir . '/stderr' );
			rmdir( $dir );
		}

		$this->assertStringContainsString( "Running SSH command: {$expected}", $stderr );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2?: array<string, string>}>
	 */
	public static function dataDockerCommandWithPipedStdin(): array {
		return [
			'docker'                  => [ 'docker:wordpress', "docker exec -i 'wordpress' sh -c" ],
			'docker, not interactive' => [ 'docker:wordpress', "docker exec -t  'wordpress' sh -c", [ 'WP_CLI_DOCKER_NO_INTERACTIVE' => '1' ] ],
			'docker-compose'          => [ 'docker-compose:wordpress', "docker compose exec -T 'wordpress' sh -c" ],
			'docker-compose-run'      => [ 'docker-compose-run:wordpress', "docker compose run -T -i -e WP_CLI_SSH_RUN=1 'wordpress' wp" ],
		];
	}

	/**
	 * The environment variables leave out the `-T` and `-i` flags.
	 *
	 * @dataProvider dataDockerComposeCommandWithDisabledFlags
	 *
	 * @param string           $scheme   Scheme of the connection.
	 * @param non-empty-string $expected End of the expected command.
	 */
	#[DataProvider( 'dataDockerComposeCommandWithDisabledFlags' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testDockerComposeCommandWithDisabledFlags( string $scheme, string $expected ): void {
		$runner_class = new ReflectionClass( Runner::class );
		$runner       = $runner_class->newInstanceWithoutConstructor();
		$method       = $runner_class->getMethod( 'generate_ssh_command' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		// A fake binary, because the command checks the version of Docker Compose.
		$dir = sys_get_temp_dir() . '/' . uniqid( 'wp-cli-test-docker-', true );
		mkdir( $dir );
		file_put_contents( $dir . '/docker', "#!/bin/sh\nexit 1\n" );
		chmod( $dir . '/docker', 0755 );

		$env = [
			'PATH'                         => getenv( 'PATH' ),
			'WP_CLI_DOCKER_NO_TTY'         => getenv( 'WP_CLI_DOCKER_NO_TTY' ),
			'WP_CLI_DOCKER_NO_INTERACTIVE' => getenv( 'WP_CLI_DOCKER_NO_INTERACTIVE' ),
			'WP_CLI_STRICT_ARGS_MODE'      => getenv( 'WP_CLI_STRICT_ARGS_MODE' ),
		];
		putenv( 'PATH=' . $dir . PATH_SEPARATOR . getenv( 'PATH' ) );
		putenv( 'WP_CLI_DOCKER_NO_TTY=1' );
		putenv( 'WP_CLI_DOCKER_NO_INTERACTIVE=1' );
		putenv( 'WP_CLI_STRICT_ARGS_MODE' );

		try {
			$bits    = [
				'scheme' => $scheme,
				'user'   => null,
				'host'   => 'web',
				'path'   => null,
			];
			$command = $method->invoke( $runner, $bits, 'wp status' );
		} finally {
			foreach ( $env as $name => $value ) {
				putenv( false === $value ? $name : "{$name}={$value}" );
			}
			unlink( $dir . '/docker' );
			rmdir( $dir );
		}

		// The fake binary is not used on Windows, where the command can also be "docker compose".
		$this->assertIsString( $command );
		$this->assertStringEndsWith( $expected, $command );
	}

	/**
	 * @return array<string, array{0: string, 1: non-empty-string}>
	 */
	public static function dataDockerComposeCommandWithDisabledFlags(): array {
		$host = escapeshellarg( 'web' );

		return [
			'docker-compose'     => [ 'docker-compose', "compose exec {$host} sh -c " . escapeshellarg( 'wp status' ) ],
			'docker-compose-run' => [ 'docker-compose-run', "compose run -e WP_CLI_SSH_RUN=1 {$host} wp status" ],
		];
	}

	/**
	 * @dataProvider dataGenerateSshCommandAliasValidation
	 * @param array<string, mixed> $alias_config
	 */
	#[DataProvider( 'dataGenerateSshCommandAliasValidation' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testGenerateSshCommandAliasValidation( array $alias_config, string $expected_error ): void {
		$class_wp_cli_capture_exit = new ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$class_wp_cli_capture_exit->setAccessible( true );
		}
		$prev_capture_exit = $class_wp_cli_capture_exit->getValue();
		$class_wp_cli_capture_exit->setValue( null, true );

		$prev_logger = \WP_CLI::get_logger();
		$logger      = new \WP_CLI\Loggers\Execution();
		\WP_CLI::set_logger( $logger );

		try {
			$runner_class = new ReflectionClass( Runner::class );
			$runner       = $runner_class->newInstanceWithoutConstructor();

			$prop_alias = $runner_class->getProperty( 'alias' );
			if ( PHP_VERSION_ID < 80100 ) {
				// @phpstan-ignore method.deprecated
				$prop_alias->setAccessible( true );
			}
			$prop_alias->setValue( $runner, 'testalias' );

			$prop_aliases = $runner_class->getProperty( 'aliases' );
			if ( PHP_VERSION_ID < 80100 ) {
				// @phpstan-ignore method.deprecated
				$prop_aliases->setAccessible( true );
			}
			$prop_aliases->setValue( $runner, [ 'testalias' => $alias_config ] );

			$method = $runner_class->getMethod( 'generate_ssh_command' );
			if ( PHP_VERSION_ID < 80100 ) {
				// @phpstan-ignore method.deprecated
				$method->setAccessible( true );
			}

			$method->invoke( $runner, [ 'host' => 'example.com' ], 'wp status' );
			$this->fail( 'Should have thrown ExitException' );
		} catch ( \WP_CLI\ExitException $e ) {
			$this->assertStringContainsString( $expected_error, $logger->stderr );
		} finally {
			$class_wp_cli_capture_exit->setValue( null, $prev_capture_exit );
			\WP_CLI::set_logger( $prev_logger );
		}
	}

	public static function dataGenerateSshCommandAliasValidation(): array {
		return [
			[ [ 'key' => '-oProxyCommand=id' ], 'Invalid SSH key: value cannot start with a hyphen.' ],
			[ [ 'proxyjump' => '-oProxyCommand=id' ], 'Invalid SSH proxyjump: value cannot start with a hyphen.' ],
			[ [ 'ssh_config' => '-oProxyCommand=id' ], 'Invalid SSH ssh_config: value cannot start with a hyphen.' ],
			// Alias values are not guaranteed to be strings, e.g. when a YAML list is used.
			[ [ 'key' => [ 'identityfile.key' ] ], 'Invalid SSH key: value must be a string.' ],
			[ [ 'proxyjump' => [ 'proxyhost' ] ], 'Invalid SSH proxyjump: value must be a string.' ],
			[ [ 'ssh_config' => [ '/path/to/ssh/config' ] ], 'Invalid SSH ssh_config: value must be a string.' ],
		];
	}

	public function testGenerateSshCommandVagrantAliasKeyOverride(): void {
		$runner_class = new ReflectionClass( Runner::class );
		$runner       = $runner_class->newInstanceWithoutConstructor();

		$prop_alias = $runner_class->getProperty( 'alias' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$prop_alias->setAccessible( true );
		}
		$prop_alias->setValue( $runner, 'testalias' );

		$prop_aliases = $runner_class->getProperty( 'aliases' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$prop_aliases->setAccessible( true );
		}
		$prop_aliases->setValue( $runner, [ 'testalias' => [ 'key' => '/custom/alias/key' ] ] );

		$cache     = \WP_CLI::get_cache();
		$cache_key = 'vagrant:';
		$cache->write(
			$cache_key,
			(string) json_encode(
				[
					'HostName'     => '127.0.0.1',
					'Port'         => '2222',
					'User'         => 'vagrant',
					'IdentityFile' => '/default/vagrant/identityfile',
				]
			)
		);

		$method = $runner_class->getMethod( 'generate_ssh_command' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		$command = $method->invoke( $runner, [ 'scheme' => 'vagrant' ], 'wp status' );
		$this->assertIsString( $command );

		$this->assertStringContainsString( sprintf( '-i %s', escapeshellarg( '/custom/alias/key' ) ), $command );
		$this->assertStringNotContainsString( '/default/vagrant/identityfile', $command );
	}

	/**
	 * @dataProvider dataGetAutocorrectMode
	 * @param string|false $env_value
	 * @param bool|null    $is_interactive
	 * @param string       $expected
	 */
	#[DataProvider( 'dataGetAutocorrectMode' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testGetAutocorrectMode( $env_value, ?bool $is_interactive, string $expected ): void {
		$prev_autocorrect = getenv( 'WP_CLI_AUTOCORRECT' );
		$prev_shell_pipe  = getenv( 'SHELL_PIPE' );

		// Force non-interactive mode so the default branch is deterministic under PHPUnit.
		putenv( 'SHELL_PIPE=1' );

		if ( false === $env_value ) {
			putenv( 'WP_CLI_AUTOCORRECT' );
		} else {
			putenv( 'WP_CLI_AUTOCORRECT=' . $env_value );
		}

		try {
			$runner_class = new ReflectionClass( Runner::class );
			$runner       = $runner_class->newInstanceWithoutConstructor();
			$this->assertSame( $expected, $runner->get_autocorrect_mode( $is_interactive ) );
		} finally {
			if ( false === $prev_autocorrect ) {
				putenv( 'WP_CLI_AUTOCORRECT' );
			} else {
				putenv( 'WP_CLI_AUTOCORRECT=' . $prev_autocorrect );
			}

			if ( false === $prev_shell_pipe ) {
				putenv( 'SHELL_PIPE' );
			} else {
				putenv( 'SHELL_PIPE=' . $prev_shell_pipe );
			}
		}
	}

	public static function dataGetAutocorrectMode(): array {
		return [
			'unset defaults to none when non-interactive' => [ false, null, 'none' ],
			'empty defaults to none when non-interactive' => [ '', null, 'none' ],
			'whitespace defaults to none when non-interactive' => [ '   ', null, 'none' ],
			'unset defaults to confirm when interactive'  => [ false, true, 'confirm' ],
			'empty defaults to confirm when interactive'  => [ '', true, 'confirm' ],
			'whitespace defaults to confirm when interactive' => [ '   ', true, 'confirm' ],
			'numeric 1 enables auto'                      => [ '1', null, 'auto' ],
			'auto enables auto'                           => [ 'auto', null, 'auto' ],
			'true enables auto'                           => [ 'true', null, 'auto' ],
			'yes enables auto'                            => [ 'yes', null, 'auto' ],
			'confirm forces prompt'                       => [ 'confirm', null, 'confirm' ],
			'prompt forces prompt'                        => [ 'prompt', null, 'confirm' ],
			'mixed-case PROMPT forces prompt'             => [ ' PROMPT ', null, 'confirm' ],
			'none disables prompt'                        => [ 'none', true, 'none' ],
			'zero disables prompt'                        => [ '0', true, 'none' ],
			'false disables prompt'                       => [ 'false', true, 'none' ],
			'no disables prompt'                          => [ 'no', true, 'none' ],
			'off disables prompt'                         => [ 'off', true, 'none' ],
		];
	}

	/**
	 * @dataProvider dataGetAutocorrectModeFromConfig
	 * @param mixed        $config_value
	 * @param string|false $env_value
	 * @param bool|null    $is_interactive
	 * @param string       $expected
	 */
	#[DataProvider( 'dataGetAutocorrectModeFromConfig' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testGetAutocorrectModeFromConfig( $config_value, $env_value, ?bool $is_interactive, string $expected ): void {
		$prev_autocorrect = getenv( 'WP_CLI_AUTOCORRECT' );
		$prev_shell_pipe  = getenv( 'SHELL_PIPE' );

		putenv( 'SHELL_PIPE=1' );

		if ( false === $env_value ) {
			putenv( 'WP_CLI_AUTOCORRECT' );
		} else {
			putenv( 'WP_CLI_AUTOCORRECT=' . $env_value );
		}

		try {
			$runner_class = new ReflectionClass( Runner::class );
			$runner       = $runner_class->newInstanceWithoutConstructor();

			$prop_extra_config = $runner_class->getProperty( 'extra_config' );
			if ( PHP_VERSION_ID < 80100 ) {
				// @phpstan-ignore method.deprecated
				$prop_extra_config->setAccessible( true );
			}
			$prop_extra_config->setValue(
				$runner,
				[
					'env' => [
						'WP_CLI_AUTOCORRECT' => $config_value,
					],
				]
			);

			$this->assertSame( $expected, $runner->get_autocorrect_mode( $is_interactive ) );
		} finally {
			if ( false === $prev_autocorrect ) {
				putenv( 'WP_CLI_AUTOCORRECT' );
			} else {
				putenv( 'WP_CLI_AUTOCORRECT=' . $prev_autocorrect );
			}

			if ( false === $prev_shell_pipe ) {
				putenv( 'SHELL_PIPE' );
			} else {
				putenv( 'SHELL_PIPE=' . $prev_shell_pipe );
			}
		}
	}

	public static function dataGetAutocorrectModeFromConfig(): array {
		return [
			'YAML boolean false disables prompt when interactive' => [ false, false, true, 'none' ],
			'YAML boolean true enables auto'   => [ true, false, null, 'auto' ],
			'YAML confirm forces prompt'       => [ 'confirm', false, null, 'confirm' ],
			'YAML empty falls back to default (non-interactive)' => [ '', false, null, 'none' ],
			'YAML empty falls back to default (interactive)' => [ '', false, true, 'confirm' ],
			'YAML whitespace falls back to default (non-interactive)' => [ ' ', false, null, 'none' ],
			'YAML whitespace falls back to default (interactive)' => [ ' ', false, true, 'confirm' ],
			'env overrides YAML boolean false' => [ false, 'confirm', null, 'confirm' ],
		];
	}

	/**
	 * @dataProvider dataGetRedirectSource
	 * @param array<int, array<string, mixed>> $backtrace
	 */
	#[DataProvider( 'dataGetRedirectSource' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testGetRedirectSource( array $backtrace, ?string $expected ): void {
		$runner_class = new ReflectionClass( Runner::class );
		$runner       = $runner_class->newInstanceWithoutConstructor();
		$method       = $runner_class->getMethod( 'get_redirect_source' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		$this->assertSame( $expected, $method->invoke( $runner, $backtrace ) );
	}

	public static function dataGetRedirectSource(): array {
		return [
			'plugin'                   => [
				[
					[ 'file' => '/var/www/wp-includes/pluggable.php' ],
					[ 'file' => '/var/www/wp-content/plugins/example-plugin/example-plugin.php' ],
				],
				'plugin "example-plugin"',
			],
			'single-file mu-plugin'    => [
				[ [ 'file' => '/var/www/wp-content/mu-plugins/redirect.php' ] ],
				'plugin "redirect"',
			],
			'theme'                    => [
				[ [ 'file' => '/var/www/wp-content/themes/example-theme/functions.php' ] ],
				'theme "example-theme"',
			],
			'frames without a file'    => [
				[
					[ 'function' => 'apply_filters' ],
					[ 'file' => '/var/www/wp-content/plugins/example-plugin/example-plugin.php' ],
				],
				'plugin "example-plugin"',
			],
			'neither plugin nor theme' => [
				[ [ 'file' => '/var/www/wp-includes/pluggable.php' ] ],
				null,
			],
			'empty backtrace'          => [
				[],
				null,
			],
		];
	}

	/**
	 * @dataProvider dataHandleExitAfterBootstrapRedirect
	 * @param array{location: string, source: string|null}|null $redirect
	 * @param string[]                                          $expected
	 * @param string[]                                          $unexpected
	 */
	#[DataProvider( 'dataHandleExitAfterBootstrapRedirect' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testHandleExitAfterBootstrapRedirect( ?array $redirect, bool $is_loading_wordpress, string $context, bool $is_halting, array $expected, array $unexpected = [] ): void {
		$class_wp_cli_capture_exit = new ReflectionProperty( 'WP_CLI', 'capture_exit' );
		$class_wp_cli_is_halting   = new ReflectionProperty( 'WP_CLI', 'is_halting' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$class_wp_cli_capture_exit->setAccessible( true );
			// @phpstan-ignore method.deprecated
			$class_wp_cli_is_halting->setAccessible( true );
		}

		$prev_capture_exit = $class_wp_cli_capture_exit->getValue();
		$prev_is_halting   = $class_wp_cli_is_halting->getValue();
		$class_wp_cli_capture_exit->setValue( null, true );
		$class_wp_cli_is_halting->setValue( null, $is_halting );

		$prev_logger = \WP_CLI::get_logger();
		$logger      = new \WP_CLI\Loggers\Execution();
		\WP_CLI::set_logger( $logger );

		$context_manager = new \WP_CLI\ContextManager();
		$current_context = new ReflectionProperty( \WP_CLI\ContextManager::class, 'current_context' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$current_context->setAccessible( true );
		}
		$current_context->setValue( $context_manager, $context );

		$runner_class = new ReflectionClass( Runner::class );
		$runner       = $runner_class->newInstanceWithoutConstructor();
		$runner->register_context_manager( $context_manager );

		$properties = [
			'bootstrap_redirect'   => $redirect,
			'is_loading_wordpress' => $is_loading_wordpress,
		];

		foreach ( $properties as $name => $value ) {
			$property = $runner_class->getProperty( $name );
			if ( PHP_VERSION_ID < 80100 ) {
				// @phpstan-ignore method.deprecated
				$property->setAccessible( true );
			}
			$property->setValue( $runner, $value );
		}

		$exited = false;

		try {
			$handler = $runner_class->getMethod( 'handle_exit_after_bootstrap_redirect' );
			if ( PHP_VERSION_ID < 80100 ) {
				// @phpstan-ignore method.deprecated
				$handler->setAccessible( true );
			}
			$handler->invoke( $runner );
		} catch ( \WP_CLI\ExitException $e ) {
			$exited = true;
			$this->assertSame( 1, $e->getCode() );
		} finally {
			$class_wp_cli_capture_exit->setValue( null, $prev_capture_exit );
			$class_wp_cli_is_halting->setValue( null, $prev_is_halting );
			\WP_CLI::set_logger( $prev_logger );
		}

		if ( empty( $expected ) ) {
			$this->assertFalse( $exited );
			$this->assertSame( '', $logger->stderr );
			return;
		}

		$this->assertTrue( $exited );
		foreach ( $expected as $string ) {
			$this->assertStringContainsString( $string, $logger->stderr );
		}
		foreach ( $unexpected as $string ) {
			$this->assertStringNotContainsString( $string, $logger->stderr );
		}
	}

	public static function dataHandleExitAfterBootstrapRedirect(): array {
		$redirect = [
			'location' => 'https://example.com/wp-admin/index.php?page=custom-dashboard',
			'source'   => 'plugin "example-plugin"',
		];

		return [
			'no redirect'                    => [ null, true, 'auto', false, [] ],
			'WordPress finished loading'     => [ $redirect, false, 'admin', false, [] ],
			'deliberate exit via WP-CLI'     => [ $redirect, true, 'admin', true, [] ],
			'admin context'                  => [
				$redirect,
				true,
				'admin',
				false,
				[
					'Error: The command did not run because WordPress stopped after a redirect to "https://example.com/wp-admin/index.php?page=custom-dashboard" triggered by the plugin "example-plugin".',
					'Try running the command again with --context=cli',
				],
			],
			'cli context and unknown source' => [
				[
					'location' => 'https://example.com/',
					'source'   => null,
				],
				true,
				'cli',
				false,
				[ 'Error: The command did not run because WordPress stopped after a redirect to "https://example.com/".' ],
				[ 'triggered by', '--context=cli' ],
			],
			'empty location'                 => [
				[
					'location' => '',
					'source'   => 'plugin "example-plugin"',
				],
				true,
				'cli',
				false,
				[ 'Error: The command did not run because WordPress stopped after a redirect triggered by the plugin "example-plugin".' ],
				[ 'redirect to' ],
			],
		];
	}

	/**
	 * @dataProvider dataFilterAliasGroupArgs
	 * @param array<int, string> $input_args
	 * @param bool               $strict_mode
	 * @param array<int, string> $expected
	 */
	#[DataProvider( 'dataFilterAliasGroupArgs' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testFilterAliasGroupArgs( array $input_args, bool $strict_mode, array $expected ): void {
		$runner_class = new ReflectionClass( Runner::class );
		$method       = $runner_class->getMethod( 'filter_alias_group_args' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		$this->assertSame( $expected, $method->invoke( null, $input_args, $strict_mode ) );
	}

	/**
	 * @return array<string, array{0: array<int, string>, 1: bool, 2: array<int, string>}>
	 */
	public static function dataFilterAliasGroupArgs(): array {
		return [
			'leading @alias with distinct global and local --context in non-strict mode' => [
				[ '@group', '--context=admin', 'rest', 'comment', 'list', '--context=edit' ],
				false,
				[ '--context=admin', 'rest', 'comment', 'list', '--context=edit' ],
			],
			'--alias flag with distinct global and local --context in non-strict mode' => [
				[ '--context=admin', '--alias=group', 'rest', 'comment', 'list', '--context=edit' ],
				false,
				[ '--context=admin', 'rest', 'comment', 'list', '--context=edit' ],
			],
			'leading @alias with trailing --allow-root and --debug preserves order' => [
				[ '@foobar', 'core', 'is-installed', '--allow-root', '--debug' ],
				false,
				[ 'core', 'is-installed', '--allow-root', '--debug' ],
			],
			'trailing --quiet is stripped in non-strict mode' => [
				[ '@both', 'option', 'get', 'home', '--quiet' ],
				false,
				[ 'option', 'get', 'home' ],
			],
			'leading --quiet is stripped in strict mode'   => [
				[ '@both', '--quiet', 'option', 'get', 'home' ],
				true,
				[ 'option', 'get', 'home' ],
			],
			'--no-quiet is preserved'                      => [
				[ '@both', '--no-quiet', 'option', 'get', 'home' ],
				false,
				[ '--no-quiet', 'option', 'get', 'home' ],
			],
			'local --quiet and --alias after command are preserved in strict mode' => [
				[ '@both', '--context=admin', 'my-cmd', '--context=edit', '--quiet', '--alias=local' ],
				true,
				[ '--context=admin', 'my-cmd', '--context=edit', '--quiet', '--alias=local' ],
			],
			'leading @alias overridden by --alias strips both' => [
				[ '@foo', '--alias=both', 'option', 'get', 'home' ],
				false,
				[ 'option', 'get', 'home' ],
			],
			'trailing --alias in non-strict mode is stripped' => [
				[ '--skip-wordpress', 'eval-file', 'print.php', '--alias=0' ],
				false,
				[ '--skip-wordpress', 'eval-file', 'print.php' ],
			],
			'--no-alias is stripped so subprocess alias is not cleared' => [
				[ '@both', '--no-alias', 'option', 'get', 'home' ],
				false,
				[ 'option', 'get', 'home' ],
			],
			'arguments after -- delimiter are never stripped' => [
				[ '@both', 'option', 'update', 'note', '--', '--quiet', '--alias=other' ],
				false,
				[ 'option', 'update', 'note', '--', '--quiet', '--alias=other' ],
			],
			'positional @-prefixed argument is preserved'  => [
				[ '@both', 'option', 'update', 'twitter_handle', '@mybrand' ],
				false,
				[ 'option', 'update', 'twitter_handle', '@mybrand' ],
			],
			'short flags before command do not prevent stripping --quiet in strict mode' => [
				[ '@both', '-v', '-f=bar', '--quiet', 'option', 'get', 'home' ],
				true,
				[ '-v', '-f=bar', 'option', 'get', 'home' ],
			],
			'no arguments after alias produces empty list' => [
				[ '@both' ],
				false,
				[],
			],
		];
	}

	/**
	 * @dataProvider dataFilterSshArgs
	 * @param array<int, string> $input_args
	 * @param bool               $strict_mode
	 * @param array<int, string> $expected
	 */
	#[DataProvider( 'dataFilterSshArgs' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testFilterSshArgs( array $input_args, bool $strict_mode, array $expected ): void {
		$runner_class = new ReflectionClass( Runner::class );
		$method       = $runner_class->getMethod( 'filter_ssh_args' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		$this->assertSame( $expected, $method->invoke( null, $input_args, $strict_mode ) );
	}

	/**
	 * @return array<string, array{0: array<int, string>, 1: bool, 2: array<int, string>}>
	 */
	public static function dataFilterSshArgs(): array {
		return [
			'strips --ssh, --ssh-args, and --alias= in normal mode' => [
				[ '--ssh=host', '--ssh-args=-v', 'option', 'get', 'home', '--alias=prod' ],
				false,
				[ 'option', 'get', 'home' ],
			],
			'preserves --alias= and --ssh after -- delimiter' => [
				[ '--alias=prod', 'option', 'update', 'note', '--', '--alias=label', '--ssh=value', '--ssh-args=-v' ],
				false,
				[ 'option', 'update', 'note', '--', '--alias=label', '--ssh=value', '--ssh-args=-v' ],
			],
			'preserves command-local --alias= and --ssh after positional arg in strict mode' => [
				[ '--alias=prod', '--ssh=host', 'my-cmd', '--alias=local', '--ssh=literal' ],
				true,
				[ 'my-cmd', '--alias=local', '--ssh=literal' ],
			],
			'strips --[no-]trust-project-config in option positions and preserves after --' => [
				[ '--trust-project-config', '--no-trust-project-config', 'option', 'update', 'note', '--trust-project-config=1', '--', '--trust-project-config', '--no-trust-project-config' ],
				false,
				[ 'option', 'update', 'note', '--', '--trust-project-config', '--no-trust-project-config' ],
			],
			'strips leading --trust-project-config and preserves command-local after positional arg in strict mode' => [
				[ '--trust-project-config', 'my-cmd', '--trust-project-config' ],
				true,
				[ 'my-cmd', '--trust-project-config' ],
			],
		];
	}

	/**
	 * @dataProvider dataHasSshOptionArg
	 * @param array<int, string> $input_args
	 * @param string             $target
	 * @param bool               $strict_mode
	 * @param bool               $expected
	 */
	#[DataProvider( 'dataHasSshOptionArg' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testHasSshOptionArg( array $input_args, string $target, bool $strict_mode, bool $expected ): void {
		$runner_class = new ReflectionClass( Runner::class );
		$method       = $runner_class->getMethod( 'has_ssh_option_arg' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		$this->assertSame( $expected, $method->invoke( null, $input_args, $target, $strict_mode ) );
	}

	/**
	 * @return array<string, array{0: array<int, string>, 1: string, 2: bool, 3: bool}>
	 */
	public static function dataHasSshOptionArg(): array {
		return [
			'matches --alias= before -- in normal mode' => [
				[ 'option', 'get', 'home', '--alias=prod' ],
				'--alias=prod',
				false,
				true,
			],
			'ignores --alias= after -- delimiter'       => [
				[ 'option', 'update', 'note', '--', '--alias=prod' ],
				'--alias=prod',
				false,
				false,
			],
			'ignores --alias= after positional arg in strict mode' => [
				[ 'my-cmd', '--alias=prod' ],
				'--alias=prod',
				true,
				false,
			],
			'matches leading --alias= in strict mode'   => [
				[ '--alias=prod', 'my-cmd' ],
				'--alias=prod',
				true,
				true,
			],
			'returns false when target is absent'       => [
				[ '--context=admin', 'option', 'get', 'home' ],
				'--alias=prod',
				false,
				false,
			],
		];
	}
}
