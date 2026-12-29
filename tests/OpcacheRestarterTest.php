<?php

use PHPUnit\Framework\Attributes\DataProvider;
use WP_CLI\Bootstrap\BootstrapState;
use WP_CLI\Bootstrap\RestartWithOpcache;
use WP_CLI\Loggers;
use WP_CLI\OpcacheRestarter;
use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;

class OpcacheRestarterTest extends TestCase {

	/**
	 * @var array<string, string|false>
	 */
	private $previous_env = [];

	/**
	 * @var mixed
	 */
	private $previous_argv;

	/**
	 * @var Loggers\Base|null
	 */
	private $previous_logger;

	/**
	 * @var string
	 */
	private $temp_dir;

	public function set_up(): void {
		parent::set_up();

		foreach ( [ OpcacheRestarter::ENV_RESTARTED, 'WP_CLI_OPCACHE', 'WP_CLI_CACHE_DIR' ] as $name ) {
			$this->previous_env[ $name ] = getenv( $name );
		}

		$this->previous_argv   = $_SERVER['argv'];
		$this->previous_logger = WP_CLI::get_logger();
		WP_CLI::set_logger( new Loggers\Execution() );
		WP_CLI::get_runner()->init_config();

		$this->temp_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-opcache-restarter-', true );
		mkdir( $this->temp_dir );
	}

	public function tear_down(): void {
		foreach ( $this->previous_env as $name => $value ) {
			putenv( false === $value ? $name : "{$name}={$value}" );
		}

		$_SERVER['argv'] = $this->previous_argv;

		if ( null !== $this->previous_logger ) {
			WP_CLI::set_logger( $this->previous_logger );
		}

		self::remove_dir( $this->temp_dir );

		parent::tear_down();
	}

	public function test_restart_runs_the_script_again_with_the_file_cache(): void {
		$cache_dir = $this->temp_dir . '/opcache';
		$output    = $this->temp_dir . '/output.json';
		$script    = $this->temp_dir . '/script.php';

		// RestartWithOpcache creates it, and OPcache doesn't start without it.
		mkdir( $cache_dir, 0700 );

		file_put_contents(
			$script,
			'<?php
			$ini = (string) php_ini_loaded_file();
			file_put_contents(
				' . var_export( $output, true ) . ',
				json_encode(
					[
						"argv"       => array_slice( $_SERVER["argv"], 1 ),
						"ini"        => $ini,
						"ini_values" => @parse_ini_file( $ini ),
						"restarted"  => getenv( ' . var_export( OpcacheRestarter::ENV_RESTARTED, true ) . ' ),
					]
				)
			);
			exit( 7 );'
		);

		$_SERVER['argv'] = [ $script, 'an argument', '--with="quotes"' ];

		$exit_code = ( new OpcacheRestarter( $cache_dir ) )->restart();

		$this->assertSame( 7, $exit_code );
		$this->assertFileExists( $output );

		$result = json_decode( (string) file_get_contents( $output ), true );
		$this->assertIsArray( $result );
		$this->assertSame( [ 'an argument', '--with="quotes"' ], $result['argv'] );

		// The restarted process is told about the temporary ini file it was started with.
		$this->assertNotSame( '', $result['ini'] );
		$this->assertSame( $result['ini'], $result['restarted'] );

		$this->assertIsArray( $result['ini_values'] );
		$this->assertSame( '1', $result['ini_values']['opcache.enable_cli'] );
		$this->assertSame( $cache_dir, $result['ini_values']['opcache.file_cache'] );
		$this->assertSame( '1', $result['ini_values']['opcache.file_cache_only'] );
		$this->assertSame( '1', $result['ini_values']['opcache.save_comments'] );
		$this->assertSame( '1', $result['ini_values']['opcache.validate_timestamps'] );

		// The path of the php.ini file is kept for `wp cli info`.
		$this->assertSame( (string) php_ini_loaded_file(), $result['ini_values']['wp_cli.php_ini'] );

		// Settings of the current process are passed on.
		$settings = ini_get_all( null, true );
		$this->assertIsArray( $settings );
		$this->assertSame( $settings['memory_limit']['global_value'], $result['ini_values']['memory_limit'] );

		// The temporary ini file and the environment variable are cleaned up.
		$this->assertIsString( $result['ini'] );
		$this->assertFileDoesNotExist( $result['ini'] );
		$this->assertFalse( getenv( OpcacheRestarter::ENV_RESTARTED ) );
	}

	public function test_restart_returns_signal_exit_code(): void {
		if ( Utils\is_windows() || ! function_exists( 'posix_kill' ) || ! function_exists( 'proc_get_status' ) || ! defined( 'SIGKILL' ) ) {
			$this->markTestSkipped( 'Requires POSIX signals and proc_get_status().' );
		}

		$cache_dir = $this->temp_dir . '/opcache';
		$ini_file  = $this->temp_dir . '/ini.txt';
		$script    = $this->temp_dir . '/kill.php';

		mkdir( $cache_dir, 0700 );

		file_put_contents(
			$script,
			'<?php
			file_put_contents( ' . var_export( $ini_file, true ) . ', (string) php_ini_loaded_file() );
			posix_kill( (int) getmypid(), ' . SIGKILL . ' );
			exit( 99 );'
		);

		$_SERVER['argv'] = [ $script ];

		$exit_code = ( new OpcacheRestarter( $cache_dir ) )->restart();

		$this->assertSame( 128 + SIGKILL, $exit_code );
		$this->assertFileExists( $ini_file );
		$tmp_ini = (string) file_get_contents( $ini_file );
		$this->assertNotSame( '', $tmp_ini );
		$this->assertFileDoesNotExist( $tmp_ini );
	}

	/**
	 * @dataProvider data_forwarded_signals
	 *
	 * @param string $signal_name Name of the signal constant to send to the parent.
	 */
	#[DataProvider( 'data_forwarded_signals' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_restart_forwards_termination_signals( $signal_name ): void {
		if (
			Utils\is_windows()
			|| ! function_exists( 'pcntl_async_signals' )
			|| ! function_exists( 'pcntl_signal' )
			|| ! function_exists( 'pcntl_signal_get_handler' )
			|| ! function_exists( 'posix_kill' )
			|| ! function_exists( 'proc_get_status' )
			|| ! function_exists( 'proc_terminate' )
			|| ! defined( $signal_name )
		) {
			$this->markTestSkipped( 'Requires pcntl, posix_kill(), proc_get_status() and proc_terminate().' );
		}

		$signal = constant( $signal_name );
		$this->assertIsInt( $signal );

		$cache_dir  = $this->temp_dir . '/opcache';
		$info_file  = $this->temp_dir . '/info.json';
		$script     = $this->temp_dir . '/signal.php';
		$parent_pid = getmypid();
		$this->assertIsInt( $parent_pid );

		mkdir( $cache_dir, 0700 );

		file_put_contents(
			$script,
			'<?php
			file_put_contents(
				' . var_export( $info_file, true ) . ',
				json_encode( [ "pid" => getmypid(), "ini" => (string) php_ini_loaded_file() ] )
			);
			posix_kill( ' . $parent_pid . ', ' . $signal . ' );
			for ( $i = 0; $i < 100; $i++ ) {
				usleep( 50000 );
			}
			exit( 99 );'
		);

		$_SERVER['argv'] = [ $script ];

		$sentinel_called  = false;
		$sentinel         = static function () use ( &$sentinel_called ) {
			$sentinel_called = true;
		};
		$previous_async   = pcntl_async_signals( true );
		$previous_handler = pcntl_signal_get_handler( $signal );
		pcntl_signal( $signal, $sentinel );

		try {
			$exit_code        = ( new OpcacheRestarter( $cache_dir ) )->restart();
			$restored_handler = pcntl_signal_get_handler( $signal );
		} finally {
			pcntl_signal( $signal, $previous_handler );
			pcntl_async_signals( $previous_async );
		}

		$this->assertFalse( $sentinel_called );
		$this->assertSame( 128 + $signal, $exit_code );
		$this->assertSame( $sentinel, $restored_handler );

		$this->assertFileExists( $info_file );
		$info = json_decode( (string) file_get_contents( $info_file ), true );
		$this->assertIsArray( $info );
		$this->assertIsInt( $info['pid'] );
		$this->assertFalse( posix_kill( $info['pid'], 0 ) );
		$this->assertIsString( $info['ini'] );
		$this->assertNotSame( '', $info['ini'] );
		$this->assertFileDoesNotExist( $info['ini'] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function data_forwarded_signals(): array {
		return [
			'SIGTERM' => [ 'SIGTERM' ],
			'SIGHUP'  => [ 'SIGHUP' ],
		];
	}

	public function test_restart_needs_a_script(): void {
		$_SERVER['argv'] = [];

		$this->assertFalse( ( new OpcacheRestarter( $this->temp_dir . '/opcache' ) )->restart() );
		$this->assertFalse( getenv( OpcacheRestarter::ENV_RESTARTED ) );
	}

	public function test_handle_restarted(): void {
		putenv( OpcacheRestarter::ENV_RESTARTED );
		$this->assertFalse( OpcacheRestarter::handle_restarted() );

		// A file this process wasn't started with is left alone.
		$file = $this->temp_dir . '/other.ini';
		touch( $file );
		putenv( OpcacheRestarter::ENV_RESTARTED . '=' . $file );

		$this->assertTrue( OpcacheRestarter::handle_restarted() );
		$this->assertFalse( getenv( OpcacheRestarter::ENV_RESTARTED ) );
		$this->assertFileExists( $file );

		$this->assertFalse( OpcacheRestarter::handle_restarted() );
	}

	public function test_is_file_cache_active(): void {
		$expected = (bool) ini_get( 'opcache.enable_cli' ) && '' !== (string) ini_get( 'opcache.file_cache' );
		$this->assertSame( $expected, OpcacheRestarter::is_file_cache_active() );
	}

	public function test_is_xdebug_active(): void {
		if ( ! extension_loaded( 'xdebug' ) ) {
			$this->assertFalse( OpcacheRestarter::is_xdebug_active() );
			return;
		}

		$this->assertIsBool( OpcacheRestarter::is_xdebug_active() );
	}

	/**
	 * @dataProvider data_no_restart
	 *
	 * @param string|false $enabled   Value of WP_CLI_OPCACHE.
	 * @param string       $cache_dir Cache directory, relative to the temporary directory.
	 */
	#[DataProvider( 'data_no_restart' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_no_restart( $enabled, $cache_dir ): void {
		putenv( false === $enabled ? 'WP_CLI_OPCACHE' : "WP_CLI_OPCACHE={$enabled}" );
		putenv( 'WP_CLI_CACHE_DIR=' . $this->temp_dir . '/' . $cache_dir );

		$this->assertFalse( RestartWithOpcache::get_cache_dir_for_restart() );
		$this->assertDirectoryDoesNotExist( $this->temp_dir . '/' . $cache_dir . '/opcache' );
	}

	/**
	 * @return array<string, array{0: string|false, 1: string}>
	 */
	public static function data_no_restart(): array {
		return [
			'not set'           => [ false, 'cache' ],
			'empty'             => [ '', 'cache' ],
			'off'               => [ 'off', 'cache' ],
			'false'             => [ 'false', 'cache' ],
			'quote in the path' => [ '1', 'ca"che' ],
		];
	}

	public function test_restart(): void {
		$this->require_opcache();

		$cache_dir = $this->temp_dir . '/cache';
		putenv( 'WP_CLI_OPCACHE=1' );
		putenv( "WP_CLI_CACHE_DIR={$cache_dir}" );

		// The tests may already run with a file cache, or with Xdebug.
		$expected = OpcacheRestarter::is_file_cache_active() || OpcacheRestarter::is_xdebug_active() ? false : $cache_dir . '/opcache';
		$this->assertSame( $expected, RestartWithOpcache::get_cache_dir_for_restart() );

		// The directory is created for the current user only.
		$this->assertDirectoryExists( $cache_dir . '/opcache' );
		if ( ! Utils\is_windows() ) {
			$this->assertSame( 0700, fileperms( $cache_dir . '/opcache' ) & 0777 );
		}
	}

	public function test_no_restart_if_the_cache_dir_cannot_be_created(): void {
		$this->require_opcache();

		touch( $this->temp_dir . '/file' );
		putenv( 'WP_CLI_OPCACHE=1' );
		putenv( 'WP_CLI_CACHE_DIR=' . $this->temp_dir . '/file' );

		$this->assertFalse( RestartWithOpcache::get_cache_dir_for_restart() );
	}

	public function test_no_restart_if_the_cache_dir_is_not_writable(): void {
		$this->require_opcache();

		$cache_dir = $this->temp_dir . '/cache';
		mkdir( $cache_dir . '/opcache', 0700, true );
		chmod( $cache_dir . '/opcache', 0500 );

		if ( is_writable( $cache_dir . '/opcache' ) ) {
			chmod( $cache_dir . '/opcache', 0700 );
			$this->markTestSkipped( 'The directory is writable anyway, e.g. for root.' );
		}

		putenv( 'WP_CLI_OPCACHE=1' );
		putenv( "WP_CLI_CACHE_DIR={$cache_dir}" );

		$this->assertFalse( RestartWithOpcache::get_cache_dir_for_restart() );

		chmod( $cache_dir . '/opcache', 0700 );
	}

	public function test_no_restart_with_a_shared_cache_dir(): void {
		$this->require_opcache();

		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Directory permissions are not checked on Windows.' );
		}

		$cache_dir = $this->temp_dir . '/cache';
		mkdir( $cache_dir . '/opcache', 0700, true );
		chmod( $cache_dir . '/opcache', 0777 );

		putenv( 'WP_CLI_OPCACHE=1' );
		putenv( "WP_CLI_CACHE_DIR={$cache_dir}" );

		$this->assertFalse( RestartWithOpcache::get_cache_dir_for_restart() );
	}

	public function test_no_restart_with_a_symlinked_cache_dir(): void {
		$this->require_opcache();

		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Directory permissions are not checked on Windows.' );
		}

		$cache_dir = $this->temp_dir . '/cache';
		mkdir( $this->temp_dir . '/private', 0700 );
		mkdir( $cache_dir );
		symlink( $this->temp_dir . '/private', $cache_dir . '/opcache' );

		putenv( 'WP_CLI_OPCACHE=1' );
		putenv( "WP_CLI_CACHE_DIR={$cache_dir}" );

		$this->assertFalse( RestartWithOpcache::get_cache_dir_for_restart() );
	}

	public function test_step_does_not_restart_if_disabled(): void {
		putenv( OpcacheRestarter::ENV_RESTARTED );
		putenv( 'WP_CLI_OPCACHE=0' );

		$state = new BootstrapState();
		$this->assertSame( $state, ( new RestartWithOpcache() )->process( $state ) );
	}

	public function test_step_does_not_restart_the_restarted_process(): void {
		putenv( 'WP_CLI_OPCACHE=1' );
		putenv( OpcacheRestarter::ENV_RESTARTED . '=' );

		$state = new BootstrapState();
		$this->assertSame( $state, ( new RestartWithOpcache() )->process( $state ) );
		$this->assertFalse( getenv( OpcacheRestarter::ENV_RESTARTED ) );
	}

	private function require_opcache(): void {
		if ( ! extension_loaded( 'Zend OPcache' ) || ! ini_get( 'opcache.enable' ) ) {
			$this->markTestSkipped( 'OPcache is not available.' );
		}
	}

	/**
	 * @param string $dir Directory to remove with its contents.
	 */
	private static function remove_dir( $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $files as $file ) {
			if ( ! $file instanceof SplFileInfo ) {
				continue;
			}

			if ( $file->isDir() && ! $file->isLink() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}

		rmdir( $dir );
	}
}
