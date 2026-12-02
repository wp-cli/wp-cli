<?php

namespace WP_CLI;

/**
 * Restarts the PHP process with OPcache's file cache enabled.
 *
 * Even when OPcache is enabled for the CLI, it keeps compiled code in shared memory,
 * which only lasts for a single process. With the file cache, compiled code is stored on
 * disk and reused by the next run, so WP-CLI, WordPress and plugins don't have to be
 * compiled every time.
 *
 * The restarted process is given a temporary ini file holding the current settings: the
 * contents of the loaded ini files, then any settings that differ from them (e.g. `-d`
 * options), then the OPcache settings. It inherits STDIN, STDOUT and STDERR, and its exit
 * code is passed on.
 *
 * @package WP_CLI
 */
final class OpcacheRestarter {

	/**
	 * Environment variable set for the restarted process, holding the temporary ini file's path.
	 *
	 * @var string
	 */
	const ENV_RESTARTED = 'WP_CLI_OPCACHE_RESTARTED';

	/**
	 * Directory for OPcache's file cache.
	 *
	 * @var string
	 */
	private $cache_dir;

	/**
	 * @param string $cache_dir Directory for OPcache's file cache.
	 */
	public function __construct( $cache_dir ) {
		$this->cache_dir = $cache_dir;
	}

	/**
	 * Whether this is the restarted process.
	 *
	 * Also clears the environment variable, so that processes WP-CLI launches can restart in
	 * turn, and removes the temporary ini file, which PHP has read by now.
	 *
	 * @return bool
	 */
	public static function handle_restarted() {
		$tmp_ini = getenv( self::ENV_RESTARTED );
		if ( false === $tmp_ini ) {
			return false;
		}

		putenv( self::ENV_RESTARTED );
		unset( $_SERVER[ self::ENV_RESTARTED ], $_ENV[ self::ENV_RESTARTED ] );

		// Only remove the file if it's the one this process was started with.
		if ( '' !== $tmp_ini && php_ini_loaded_file() === $tmp_ini ) {
			@unlink( $tmp_ini );
		}

		return true;
	}

	/**
	 * Whether OPcache's file cache is used by the current process.
	 *
	 * @return bool
	 */
	public static function is_file_cache_active() {
		return (bool) ini_get( 'opcache.enable_cli' ) && '' !== (string) ini_get( 'opcache.file_cache' );
	}

	/**
	 * Whether Xdebug is loaded and does anything.
	 *
	 * @return bool
	 */
	public static function is_xdebug_active() {
		if ( ! extension_loaded( 'xdebug' ) ) {
			return false;
		}

		// Xdebug 3 can be loaded with all its features off. Xdebug 2 is always active.
		if ( function_exists( 'xdebug_info' ) ) {
			$modes = xdebug_info( 'mode' );
			return is_array( $modes ) && [] !== $modes;
		}

		return true;
	}

	/**
	 * Restart PHP with the file cache and exit with the restarted process's exit code.
	 *
	 * Returns if the process can't be restarted, so that WP-CLI runs as usual.
	 *
	 * @return void
	 */
	public function restart() {
		$args = [];
		if ( isset( $_SERVER['argv'] ) && is_array( $_SERVER['argv'] ) ) {
			foreach ( $_SERVER['argv'] as $arg ) {
				$args[] = (string) $arg;
			}
		}

		if ( [] === $args || ! is_executable( PHP_BINARY ) ) {
			\WP_CLI::debug( 'Not restarting with OPcache: cannot tell how PHP was started.', 'bootstrap' );
			return;
		}

		// Before PHP 7.4, the command is run through the shell, and escapeshellarg() isn't
		// reliable for cmd.exe.
		if ( PHP_VERSION_ID < 70400 && Utils\is_windows() ) {
			\WP_CLI::debug( 'Not restarting with OPcache: needs PHP 7.4 or later on Windows.', 'bootstrap' );
			return;
		}

		$tmp_ini = $this->write_tmp_ini();
		if ( false === $tmp_ini ) {
			\WP_CLI::debug( 'Not restarting with OPcache: could not write a temporary ini file.', 'bootstrap' );
			return;
		}

		$command = array_values( array_merge( [ PHP_BINARY, '-n', '-c', $tmp_ini ], $args ) );
		if ( PHP_VERSION_ID < 70400 ) {
			$command = implode( ' ', array_map( 'escapeshellarg', $command ) );
		}

		\WP_CLI::debug( "Restarting with OPcache's file cache in {$this->cache_dir}", 'bootstrap' );

		putenv( self::ENV_RESTARTED . '=' . $tmp_ini );

		$process = proc_open( $command, [ STDIN, STDOUT, STDERR ], $pipes );
		if ( ! is_resource( $process ) ) {
			putenv( self::ENV_RESTARTED );
			@unlink( $tmp_ini );
			\WP_CLI::debug( 'Not restarting with OPcache: could not start PHP.', 'bootstrap' );
			return;
		}

		self::ignore_interrupts();
		$exit_code = proc_close( $process );

		// The restarted process removes it, unless it failed early.
		@unlink( $tmp_ini );

		exit( $exit_code < 0 ? 1 : $exit_code );
	}

	/**
	 * Write the settings for the restarted process to a temporary ini file.
	 *
	 * @return string|false Path to the file, or false on failure.
	 */
	private function write_tmp_ini() {
		$ini_files = [];

		$loaded = php_ini_loaded_file();
		if ( false !== $loaded ) {
			$ini_files[] = $loaded;
		}

		$scanned = php_ini_scanned_files();
		if ( false !== $scanned ) {
			foreach ( explode( ',', $scanned ) as $file ) {
				$file = trim( $file );
				if ( '' !== $file ) {
					$ini_files[] = $file;
				}
			}
		}

		$content = '';
		foreach ( $ini_files as $file ) {
			$data = @file_get_contents( $file );
			if ( false === $data ) {
				return false;
			}
			$content .= $data . PHP_EOL;
		}

		// Settings that differ from the ini files, like `-d` options. The global value doesn't
		// include changes made with ini_set().
		$from_files = @parse_ini_string( $content ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid lines only mean more settings are written.
		if ( ! is_array( $from_files ) ) {
			$from_files = [];
		}

		$settings = ini_get_all( null, true );
		if ( ! is_array( $settings ) ) {
			return false;
		}

		// A new section ends any `[PATH=...]` or `[HOST=...]` section the ini files end with,
		// whose settings would only apply to some scripts or hosts.
		$content .= PHP_EOL . '[wp-cli]' . PHP_EOL . '; Settings that differ from the ini files' . PHP_EOL;
		foreach ( $settings as $name => $details ) {
			$value = $details['global_value'];
			if ( ! is_string( $value ) || ( isset( $from_files[ $name ] ) && $from_files[ $name ] === $value ) ) {
				continue;
			}
			$content .= $name . '="' . addcslashes( $value, '\\"' ) . '"' . PHP_EOL;
		}

		// The restarted process keeps the other settings, including OPcache settings from the
		// ini files that had no effect while OPcache was off for the CLI. So these are always set:
		//
		// - `opcache.file_cache_only`: Only the file cache is used, without shared memory. It's
		//   faster for a single short-lived process, and a preload script configured for the web
		//   server (`opcache.preload`) isn't run. JIT needs shared memory, so it's not used.
		// - `opcache.save_comments`: Commands are defined by their doc comments.
		// - `opcache.validate_timestamps`: Edited files have to be compiled again.
		$content .= PHP_EOL . '; WP-CLI OPcache file cache' . PHP_EOL
			. 'opcache.enable_cli=1' . PHP_EOL
			. 'opcache.file_cache="' . $this->cache_dir . '"' . PHP_EOL
			. 'opcache.file_cache_only=1' . PHP_EOL
			. 'opcache.save_comments=1' . PHP_EOL
			. 'opcache.validate_timestamps=1' . PHP_EOL;

		$tmp_ini = @tempnam( sys_get_temp_dir(), 'wp-cli-opcache-' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is handled.
		if ( false === $tmp_ini ) {
			return false;
		}

		if ( false === @file_put_contents( $tmp_ini, $content ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is handled.
			@unlink( $tmp_ini );
			return false;
		}

		return $tmp_ini;
	}

	/**
	 * Leave Ctrl+C to the restarted process, which gets it as well.
	 *
	 * A handler is set instead of ignoring the signal, as an ignored signal would stay ignored
	 * in the restarted process.
	 *
	 * @return void
	 */
	private static function ignore_interrupts() {
		if ( function_exists( 'pcntl_async_signals' ) && function_exists( 'pcntl_signal' ) && defined( 'SIGINT' ) ) {
			pcntl_async_signals( true );
			pcntl_signal( SIGINT, static function () {} );
		} elseif ( function_exists( 'sapi_windows_set_ctrl_handler' ) ) {
			// phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.sapi_windows_set_ctrl_handlerFound -- Checked with function_exists().
			sapi_windows_set_ctrl_handler( static function () {} );
		}
	}
}
