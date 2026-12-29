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
 * options), then the OPcache settings. Extensions loaded only via `-d extension=...` or
 * `-d zend_extension=...` are not carried over, because PHP does not expose those
 * directives through `ini_get_all()`. It inherits STDIN, STDOUT and STDERR, forwards
 * SIGTERM and SIGHUP where `pcntl` is available, and passes on the exit code (or
 * `128 + signal` when terminated by a signal).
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
	 * Run the current script again, in a PHP process with the file cache.
	 *
	 * @return int|false The restarted process's exit code, or false if it couldn't be started,
	 *                   so that WP-CLI runs as usual.
	 */
	public function restart() {
		$argv = isset( $_SERVER['argv'] ) && is_array( $_SERVER['argv'] ) ? $_SERVER['argv'] : [];
		$args = [];
		foreach ( $argv as $arg ) {
			if ( is_string( $arg ) ) {
				$args[] = $arg;
			}
		}

		if ( [] === $args || count( $args ) !== count( $argv ) || ! is_executable( PHP_BINARY ) ) {
			\WP_CLI::debug( 'Not restarting with OPcache: cannot tell how PHP was started.', 'bootstrap' );
			return false;
		}

		// Before PHP 7.4, the command is run through the shell, and escapeshellarg() isn't
		// reliable for cmd.exe.
		if ( PHP_VERSION_ID < 70400 && Utils\is_windows() ) {
			\WP_CLI::debug( 'Not restarting with OPcache: needs PHP 7.4 or later on Windows.', 'bootstrap' );
			return false;
		}

		\WP_CLI::debug( "Restarting with OPcache's file cache in {$this->cache_dir}", 'bootstrap' );

		$tmp_ini = $this->write_tmp_ini();
		if ( false === $tmp_ini ) {
			\WP_CLI::debug( 'Not restarting with OPcache: could not write a temporary ini file.', 'bootstrap' );
			return false;
		}

		$command = array_values( array_merge( [ PHP_BINARY, '-n', '-c', $tmp_ini ], $args ) );
		if ( PHP_VERSION_ID < 70400 ) {
			// Replace the shell so signals and exit status apply to PHP itself.
			$command = 'exec ' . implode( ' ', array_map( 'escapeshellarg', $command ) );
		}

		$can_poll    = ! Utils\is_windows() && function_exists( 'proc_get_status' );
		$can_forward = $can_poll && function_exists( 'proc_terminate' );

		/** @var list<int> $pending_signals */
		$pending_signals = [];
		$restore_signals = self::handle_signals( $pending_signals, $can_poll, $can_forward );

		putenv( self::ENV_RESTARTED . '=' . $tmp_ini );

		$process = proc_open( $command, [ STDIN, STDOUT, STDERR ], $pipes );
		putenv( self::ENV_RESTARTED );

		if ( ! is_resource( $process ) ) {
			$restore_signals();
			@unlink( $tmp_ini );
			\WP_CLI::debug( 'Not restarting with OPcache: could not start PHP.', 'bootstrap' );
			return false;
		}

		$exit_code = self::wait_for_process( $process, $can_poll, $pending_signals );
		$restore_signals();

		// The restarted process removes it, unless it failed early.
		@unlink( $tmp_ini );

		return $exit_code;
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
				$file = trim( $file, " \n\r\t" );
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
		// include changes made with ini_set(). PHP does not expose `extension` or
		// `zend_extension` in ini_get_all() or get_cfg_var(), so extensions loaded only via
		// `-d` are not carried over.
		$from_files = @parse_ini_string( $content ) ?: []; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid lines only mean more settings are written.

		// A new section ends any `[PATH=...]` or `[HOST=...]` section the ini files end with,
		// whose settings would only apply to some scripts or hosts.
		$content .= PHP_EOL . '[wp-cli]' . PHP_EOL . '; Settings that differ from the ini files' . PHP_EOL;
		foreach ( ini_get_all( null, true ) ?: [] as $name => $details ) {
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
		//
		// `wp_cli.php_ini` keeps the path of the php.ini file, for `wp cli info`.
		$content .= PHP_EOL . '; WP-CLI OPcache file cache' . PHP_EOL
			. 'wp_cli.php_ini="' . addcslashes( false !== $loaded ? $loaded : '', '\\"' ) . '"' . PHP_EOL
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
	 * Wait for the restarted process to exit, forwarding queued termination signals.
	 *
	 * @param resource  $process         Process resource from `proc_open()`.
	 * @param bool      $can_poll        Whether `proc_get_status()` can be used to poll.
	 * @param list<int> $pending_signals Signals queued by `handle_signals()` to forward.
	 * @return int Exit code, or `128 + signal` when terminated by a signal.
	 */
	private static function wait_for_process( $process, $can_poll, array &$pending_signals ) {
		if ( ! $can_poll ) {
			$exit_code = proc_close( $process );
			return $exit_code < 0 ? 1 : $exit_code;
		}

		$exit_code = -1;
		while ( true ) {
			$status = proc_get_status( $process );
			if ( ! $status['running'] ) {
				$exit_code = $status['signaled'] && $status['termsig'] > 0
					? 128 + $status['termsig']
					: $status['exitcode'];
				break;
			}

			// Forward only while the child has not been reaped, so its PID cannot be reused.
			while ( null !== ( $signal = array_shift( $pending_signals ) ) ) {
				@proc_terminate( $process, $signal ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The child may have just exited.
			}

			// Interrupted early by SIGCHLD, SIGTERM or SIGHUP when pcntl is available.
			usleep( 10000 );
		}

		$close_code = proc_close( $process );
		if ( $exit_code < 0 ) {
			$exit_code = $close_code;
		}

		return $exit_code < 0 ? 1 : $exit_code;
	}

	/**
	 * Leave Ctrl+C to the restarted process, and queue SIGTERM and SIGHUP to forward to it.
	 *
	 * Handlers are set instead of ignoring signals, as an ignored signal would stay ignored
	 * in the restarted process. Signals that were already ignored (e.g. SIGHUP under nohup)
	 * are left alone so the restarted process inherits that.
	 *
	 * @param list<int> $pending_signals Receives queued signal numbers to forward.
	 * @param bool      $can_poll        Whether the caller polls with `proc_get_status()`.
	 * @param bool      $can_forward     Whether queued signals can be forwarded to the child.
	 * @return callable(): void Restores the previous handling.
	 */
	private static function handle_signals( array &$pending_signals, $can_poll, $can_forward ) {
		$noop = static function () {};

		if ( function_exists( 'pcntl_async_signals' ) && function_exists( 'pcntl_signal' ) && function_exists( 'pcntl_signal_get_handler' ) ) {
			$async    = pcntl_async_signals( true );
			$previous = [];
			$handlers = [];

			if ( defined( 'SIGINT' ) ) {
				$handlers[ SIGINT ] = $noop;
			}

			if ( $can_forward ) {
				$forward = static function ( int $signal ) use ( &$pending_signals ) {
					$pending_signals[] = $signal;
				};

				if ( defined( 'SIGTERM' ) ) {
					$handlers[ SIGTERM ] = $forward;
				}
				if ( defined( 'SIGHUP' ) ) {
					$handlers[ SIGHUP ] = $forward;
				}
			}

			foreach ( $handlers as $signal => $handler ) {
				$existing = pcntl_signal_get_handler( $signal );
				if ( ! defined( 'SIG_IGN' ) || SIG_IGN !== $existing ) {
					$previous[ $signal ] = $existing;
					pcntl_signal( $signal, $handler, false );
				}
			}

			// Wake usleep() as soon as the child exits instead of waiting out the poll interval.
			if ( $can_poll && defined( 'SIGCHLD' ) ) {
				$previous[ SIGCHLD ] = pcntl_signal_get_handler( SIGCHLD );
				pcntl_signal( SIGCHLD, $noop, false );
			}

			return static function () use ( $async, $previous ) {
				foreach ( $previous as $signal => $handler ) {
					pcntl_signal( $signal, $handler );
				}
				pcntl_async_signals( $async );
			};
		}

		// phpcs:disable PHPCompatibility.FunctionUse.NewFunctions.sapi_windows_set_ctrl_handlerFound -- Checked with function_exists().
		if ( function_exists( 'sapi_windows_set_ctrl_handler' ) ) {
			sapi_windows_set_ctrl_handler( $noop );

			return static function () use ( $noop ) {
				sapi_windows_set_ctrl_handler( $noop, false );
			};
		}
		// phpcs:enable

		return static function () {};
	}
}
