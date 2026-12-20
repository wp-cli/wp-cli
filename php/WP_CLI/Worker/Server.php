<?php

namespace WP_CLI\Worker;

use cli\Streams;
use WP_CLI;
use WP_CLI\Fetchers;
use WP_CLI\Loggers;
use WP_CLI\Runner;

/**
 * Copy-on-write fork worker server embedded in WP-CLI.
 *
 * After a cold WP-CLI invocation finishes loading WordPress (right after
 * `after_wp_load`, before running the command), this server can fork a
 * short-lived background worker holding the pristine loaded WordPress memory
 * image. Subsequent invocations for the same site and boot profile connect over
 * a private Unix domain socket and execute inside copy-on-write forked children
 * with fresh database connections and flushed in-memory object caches.
 *
 * Any change to WordPress options (other than safe runtime options such as
 * transients, cron, term children caches, user_count, or role definitions
 * refreshed per child), active plugins, themes, or watched files immediately
 * invalidates all workers for that site before control returns to the caller.
 *
 * @package WP_CLI\Worker
 */
final class Server {

	/**
	 * Idle timeout in seconds before a resident worker exits automatically.
	 */
	const IDLE_TIMEOUT_SECONDS = 15;

	/**
	 * Maximum requests served by a single worker process before exiting cleanly.
	 */
	const MAX_REQUESTS = 500;

	/**
	 * Maximum number of concurrent forked command children per worker process.
	 */
	const MAX_CONCURRENT_JOBS = 16;

	/**
	 * Backpressure threshold (bytes) for per-client outbound frame buffering.
	 * When a slow stdout consumer lets the buffer reach this cap, the worker
	 * pauses reading from the child's pipes instead of timing out or killing it.
	 */
	const MAX_WRITE_BUF_BYTES = 262144;

	/**
	 * Options whose updates are immediately visible to forked children without
	 * reloading WordPress (every child starts with a flushed object cache and
	 * re-initializes `wp_roles()`).
	 *
	 * @var string[]
	 */
	const IGNORED_OPTIONS = [ 'cron', 'user_count' ];

	/**
	 * Core WordPress options whose changes always affect loaded boot state.
	 *
	 * @var array<string, true>
	 */
	const CRITICAL_BOOT_OPTIONS = [
		'active_plugins'          => true,
		'active_sitewide_plugins' => true,
		'blog_charset'            => true,
		'blogdescription'         => true,
		'blogname'                => true,
		'category_base'           => true,
		'current_theme'           => true,
		'db_version'              => true,
		'gmt_offset'              => true,
		'hack_file'               => true,
		'home'                    => true,
		'permalink_structure'     => true,
		'rewrite_rules'           => true,
		'sidebars_widgets'        => true,
		'siteurl'                 => true,
		'stylesheet'              => true,
		'tag_base'                => true,
		'template'                => true,
		'timezone_string'         => true,
		'use_balanceTags'         => true,
		'WPLANG'                  => true,
	];

	/**
	 * Options read via `get_option()` during WordPress bootstrap (before `after_wp_load`).
	 * Empty if running on an older WordPress version without the generic `pre_option` filter.
	 *
	 * @var array<string, true>
	 */
	private static $boot_read_options = [];

	/**
	 * Boot-state invalidation reasons collected during command execution.
	 *
	 * @var string[]
	 */
	private static $invalidation_reasons = [];

	/**
	 * Non-ignored, non-transient option names modified during command execution.
	 * Forwarded to peer workers so each profile evaluates its own boot dependencies.
	 *
	 * @var array<string, true>
	 */
	private static $changed_options = [];

	/**
	 * Site invalidation generation token snapshotted before WordPress began loading.
	 *
	 * @var string
	 */
	private static $boot_site_gen = '0';

	/**
	 * Whether a parent cold invocation has already registered invalidation tracking.
	 *
	 * @var bool
	 */
	private static $watching_cold_parent = false;

	/**
	 * Child PIDs whose exit status was already reported early and are awaiting
	 * non-blocking `pcntl_waitpid(WNOHANG)` reaping.
	 *
	 * @var array<int, true>
	 */
	private static $pending_reap_pids = [];

	/**
	 * Command prefixes already materialized in the worker parent process so
	 * forked children inherit loaded classes and parsed docblocks copy-on-write.
	 *
	 * @var array<string, true>
	 */
	private static $materialized_commands = [];

	/**
	 * Persistent `/dev/null` handles keeping OS file descriptors 0, 1, and 2
	 * occupied in the worker process so sockets never reuse those descriptor numbers.
	 *
	 * @var array<int, resource>
	 */
	private static $devnull_streams = [];

	/**
	 * Checks whether the current PHP runtime supports spawning a fork worker.
	 *
	 * @return bool
	 */
	public static function is_supported() {
		return DIRECTORY_SEPARATOR !== '\\'
			&& function_exists( 'pcntl_fork' )
			&& function_exists( 'pcntl_waitpid' )
			&& function_exists( 'posix_setsid' )
			&& function_exists( 'stream_socket_server' )
			&& function_exists( 'stream_socket_pair' );
	}

	/**
	 * Safely verifies an existing worker directory (without mutating permissions on
	 * symlinks or foreign-owned targets), or creates a new private `0700` directory.
	 *
	 * @param string $worker_dir Worker runtime directory path.
	 * @return bool True if `$worker_dir` exists and passes strict `0700` ownership checks.
	 */
	private static function ensure_secure_worker_dir( $worker_dir ) {
		if ( is_link( $worker_dir ) || file_exists( $worker_dir ) ) {
			return Protocol::verify_secure_worker_dir( $worker_dir );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @mkdir( $worker_dir, 0700, true ) && ! is_dir( $worker_dir ) ) {
			return false;
		}

		return Protocol::verify_secure_worker_dir( $worker_dir );
	}

	/**
	 * Checks whether this cold process should still notify existing site workers
	 * about mutations even when worker dispatch/startup is disabled for this call.
	 *
	 * @param string $worker_dir Worker runtime directory path.
	 * @return bool
	 */
	private static function should_invalidate_existing_workers( $worker_dir ) {
		if ( DIRECTORY_SEPARATOR === '\\' || getenv( 'WP_CLI_WORKER_CHILD' ) || getenv( 'WP_CLI_BATCH_WORKER' ) ) {
			return false;
		}

		return is_dir( $worker_dir );
	}

	/**
	 * Begins recording every option name read via `get_option()` during WordPress
	 * bootstrap so the fork worker knows the exact set of boot-dependent options.
	 *
	 * @return void
	 */
	public static function begin_boot_option_tracking() {
		if ( ! self::is_supported() || Protocol::is_disabled_by_env() ) {
			return;
		}

		self::$boot_read_options = [];
		self::$boot_site_gen     = '0';

		if ( defined( 'ABSPATH' ) ) {
			$real_abspath = realpath( ABSPATH );
			if ( false !== $real_abspath ) {
				$worker_dir = Protocol::get_worker_dir();
				if ( self::ensure_secure_worker_dir( $worker_dir ) ) {
					$site_hash = Protocol::site_hash( $real_abspath );
					$gen       = Protocol::read_site_generation( $worker_dir, $site_hash );
					if ( '0' === $gen && Protocol::bump_site_generation( $worker_dir, $site_hash ) ) {
						$gen = Protocol::read_site_generation( $worker_dir, $site_hash );
					}
					self::$boot_site_gen = $gen;
				}
			}
		}

		WP_CLI::add_wp_hook(
			'pre_option',
			[ self::class, 'record_boot_option' ],
			defined( 'PHP_INT_MIN' ) ? PHP_INT_MIN : -2147483648, // phpcs:ignore PHPCompatibility.Constants.NewConstants.php_int_minFound
			2
		);
	}

	/**
	 * Records an option key queried during WordPress bootstrap.
	 *
	 * @param mixed  $pre    Short-circuit value.
	 * @param string $option Option name.
	 * @return mixed Unmodified `$pre`.
	 */
	public static function record_boot_option( $pre, $option ) {
		if ( is_string( $option ) ) {
			self::$boot_read_options[ $option ] = true;
		}

		return $pre;
	}

	/**
	 * Stops recording boot-time option reads so post-bootstrap calls incur no hook overhead.
	 *
	 * @return void
	 */
	private static function stop_boot_option_tracking() {
		if ( function_exists( 'remove_filter' ) ) {
			remove_filter(
				'pre_option',
				[ self::class, 'record_boot_option' ],
				defined( 'PHP_INT_MIN' ) ? PHP_INT_MIN : -2147483648 // phpcs:ignore PHPCompatibility.Constants.NewConstants.php_int_minFound
			);
		}
	}

	/**
	 * Called right after WordPress finishes loading in `Runner::load_wordpress()`,
	 * while WordPress is in a pristine post-`after_wp_load` state and before the
	 * command executes.
	 *
	 * @param Runner $runner Active WP-CLI Runner instance.
	 * @return void
	 */
	public static function maybe_start_after_wp_load( Runner $runner ) {
		self::stop_boot_option_tracking();

		$worker_dir = Protocol::get_worker_dir();

		if ( ! self::is_supported() || Protocol::is_disabled_by_env() ) {
			// Even when worker execution/startup is disabled for this invocation
			// (e.g. `WP_CLI_DISABLE_WORKER=1`), still invalidate any already-running
			// site workers if this command mutates boot state.
			if ( self::should_invalidate_existing_workers( $worker_dir ) && defined( 'ABSPATH' ) ) {
				$real_abspath = realpath( ABSPATH );
				if ( false !== $real_abspath ) {
					$site_hash = Protocol::site_hash( $real_abspath );
					$first_arg = isset( $runner->arguments[0] ) ? (string) $runner->arguments[0] : '';
					if ( isset( Protocol::INVALIDATING_ISOLATED_COMMANDS[ $first_arg ] ) || Protocol::is_mutating_boot_command( $runner->arguments ) ) {
						self::register_unconditional_shutdown_invalidation( $worker_dir, $site_hash );
					} else {
						self::watch_cold_parent_for_invalidation( $worker_dir, $site_hash );
					}
				}
			}
			return;
		}

		$cwd         = getcwd();
		$argv_global = $GLOBALS['argv'] ?? null;
		if ( false === $cwd || ! is_array( $argv_global ) ) {
			return;
		}

		$php_binary = PHP_BINARY;

		/** @var string[] $raw_argv */
		$raw_argv = array_values(
			array_map(
				static function ( $v ) {
					return is_scalar( $v ) ? (string) $v : '';
				},
				$argv_global
			)
		);

		$ctx = Protocol::parse_cli_context( $raw_argv, $cwd, WP_CLI_ROOT, $php_binary );

		// Ensure the parsed worker profile identifies the exact WordPress install that booted
		// (e.g. decline startup if a local `wp-cli.yml` redirected `path:` to another install).
		$real_abspath = defined( 'ABSPATH' ) ? realpath( rtrim( ABSPATH, '/\\' ) ) : false;
		if ( null !== $ctx ) {
			$real_ctx_root = realpath( rtrim( $ctx['wp_root'], '/\\' ) );
			if ( false === $real_abspath || false === $real_ctx_root || $real_abspath !== $real_ctx_root ) {
				$ctx = null;
			}
		}

		if ( null === $ctx ) {
			if ( false !== $real_abspath ) {
				$site_hash = Protocol::site_hash( $real_abspath );
				$first_arg = isset( $runner->arguments[0] ) ? (string) $runner->arguments[0] : '';
				if ( isset( Protocol::INVALIDATING_ISOLATED_COMMANDS[ $first_arg ] ) || Protocol::is_mutating_boot_command( $runner->arguments ) ) {
					self::register_unconditional_shutdown_invalidation( $worker_dir, $site_hash );
				} else {
					self::watch_cold_parent_for_invalidation( $worker_dir, $site_hash );
				}
			}
			return;
		}

		$site_hash = Protocol::site_hash( $ctx['wp_root'] );
		$sock_path = Protocol::socket_path( $worker_dir, $ctx );

		if ( Protocol::is_mutating_boot_command( $ctx['pos_args'] ) ) {
			self::register_unconditional_shutdown_invalidation( $worker_dir, $site_hash );
			return;
		}

		if ( ! self::ensure_secure_worker_dir( $worker_dir ) ) {
			return;
		}

		// Skip spawning a persistent worker when external object-cache or database
		// drop-ins are active (e.g. Redis, Memcached, HyperDB/LudicrousDB), since
		// their boot-time connections cannot be safely closed & reconnected around fork.
		if ( ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() )
			|| ( defined( 'WP_CONTENT_DIR' )
				&& ( is_file( WP_CONTENT_DIR . '/object-cache.php' ) || is_file( WP_CONTENT_DIR . '/db.php' ) ) )
		) {
			self::watch_cold_parent_for_invalidation( $worker_dir, $site_hash );
			return;
		}

		// Do not spawn a persistent background worker if the caller holds advisory
		// file locks (e.g. `flock -n job.lock wp ...`), which the forked worker
		// would otherwise inherit and hold open after the caller exits.
		if ( self::has_inherited_extra_fds() ) {
			self::watch_cold_parent_for_invalidation( $worker_dir, $site_hash );
			return;
		}

		/** @var \wpdb|null $wpdb */
		global $wpdb;
		if ( isset( $wpdb ) && isset( $wpdb->dbh ) && $wpdb->dbh instanceof \mysqli ) {
			// Never disrupt a session where bootstrap code disabled autocommit.
			$prev_suppress = $wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$autocommit = $wpdb->get_var( 'SELECT @@autocommit' );
			$wpdb->suppress_errors( $prev_suppress );
			if ( null !== $autocommit && '1' !== (string) $autocommit ) {
				self::watch_cold_parent_for_invalidation( $worker_dir, $site_hash );
				return;
			}
		}

		$watched_paths = self::collect_watched_mtimes( $ctx['wp_root'], $ctx['wp_config'], $cwd );

		$had_db = isset( $wpdb ) && method_exists( $wpdb, 'close' ) && method_exists( $wpdb, 'db_connect' );
		if ( $had_db ) {
			$wpdb->close();
		}

		$lock_path = substr( $sock_path, 0, -5 ) . '.lock';
		if ( is_link( $lock_path ) ) {
			if ( $had_db ) {
				$wpdb->db_connect();
			}
			return;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$lock_fp = @fopen( $lock_path, 'c+' );
		if ( ! is_resource( $lock_fp ) ) {
			if ( $had_db ) {
				$wpdb->db_connect();
			}
			return;
		}

		if ( ! flock( $lock_fp, LOCK_EX | LOCK_NB ) ) {
			fclose( $lock_fp );
			if ( $had_db ) {
				$wpdb->db_connect();
			}
			self::watch_cold_parent_for_invalidation( $worker_dir, $site_hash );
			return;
		}

		$pid = pcntl_fork();

		if ( -1 === $pid ) {
			flock( $lock_fp, LOCK_UN );
			fclose( $lock_fp );
			if ( $had_db ) {
				$wpdb->db_connect();
			}
			return;
		}

		if ( 0 === $pid ) {
			self::run_worker_loop( $worker_dir, $site_hash, $sock_path, $lock_path, $lock_fp, $watched_paths, $runner, self::$boot_site_gen );
			exit( 0 );
		}

		fclose( $lock_fp );

		if ( $had_db ) {
			$wpdb->db_connect();
		}

		self::watch_cold_parent_for_invalidation( $worker_dir, $site_hash );
	}

	/**
	 * Invalidates all workers for the current site if a cold command runs before
	 * WordPress loads (e.g. `wp db reset`, `wp config set`, `wp core update`).
	 *
	 * @param string   $wp_root WordPress ABSPATH.
	 * @param string[] $args    Command arguments.
	 * @return void
	 */
	public static function maybe_invalidate_for_before_wp_command( $wp_root, array $args ) {
		if ( empty( $args ) || '' === $wp_root ) {
			return;
		}

		$worker_dir = Protocol::get_worker_dir();
		if ( ! self::should_invalidate_existing_workers( $worker_dir ) ) {
			return;
		}

		$cmd = $args[0];
		if ( ! isset( Protocol::INVALIDATING_ISOLATED_COMMANDS[ $cmd ] ) ) {
			return;
		}

		$real = realpath( $wp_root );
		if ( false === $real ) {
			return;
		}

		$site_hash = Protocol::site_hash( $real );
		self::register_unconditional_shutdown_invalidation( $worker_dir, $site_hash );
	}

	/**
	 * Registers a shutdown hook to unconditionally invalidate all workers for `$site_hash`.
	 *
	 * @param string $worker_dir Worker runtime directory.
	 * @param string $site_hash  Site hash prefix.
	 * @return void
	 */
	private static function register_unconditional_shutdown_invalidation( $worker_dir, $site_hash ) {
		register_shutdown_function(
			static function () use ( $worker_dir, $site_hash ) {
				Protocol::invalidate_site_workers( $worker_dir, $site_hash );
			}
		);
	}

	/**
	 * Watches WordPress hooks during a cold parent invocation and invalidates site
	 * workers on shutdown if any boot-relevant state changed.
	 *
	 * @param string $worker_dir Worker runtime directory.
	 * @param string $site_hash  Site hash prefix.
	 * @return void
	 */
	private static function watch_cold_parent_for_invalidation( $worker_dir, $site_hash ) {
		if ( self::$watching_cold_parent ) {
			return;
		}

		self::$watching_cold_parent = true;
		self::$invalidation_reasons = [];
		self::$changed_options      = [];
		self::attach_mutation_watchers();

		register_shutdown_function(
			static function () use ( $worker_dir, $site_hash ) {
				if ( ! empty( self::$invalidation_reasons ) ) {
					Protocol::invalidate_site_workers( $worker_dir, $site_hash );
				} elseif ( ! empty( self::$changed_options ) ) {
					$payload = json_encode( [ 'options' => array_keys( self::$changed_options ) ] );
					Protocol::invalidate_site_workers( $worker_dir, $site_hash, null, is_string( $payload ) ? $payload : '' );
				}
			}
		);
	}

	/**
	 * Reaps any finished command children without blocking.
	 *
	 * @param bool $block When true, waits until all pending children have exited.
	 * @return void
	 */
	private static function reap_children( $block = false ) {
		if ( empty( self::$pending_reap_pids ) ) {
			return;
		}

		$flags = $block ? 0 : WNOHANG;
		foreach ( array_keys( self::$pending_reap_pids ) as $pid ) {
			$status = 0;
			$res    = pcntl_waitpid( $pid, $status, $flags );
			if ( $res === $pid || -1 === $res ) {
				unset( self::$pending_reap_pids[ $pid ] );
			}
		}
	}

	/**
	 * Pre-materializes the target lazy command in the worker parent process before
	 * forking, so repeated invocations of the same command skip autoloading,
	 * `ReflectionClass`, and docblock parsing via copy-on-write memory sharing.
	 *
	 * @param Runner   $runner   Loaded WP-CLI Runner.
	 * @param string[] $pos_args Positional CLI arguments.
	 * @return void
	 */
	private static function maybe_prematerialize_command( Runner $runner, array $pos_args ) {
		if ( empty( $pos_args ) ) {
			return;
		}

		$prefix = array_slice( $pos_args, 0, min( 3, count( $pos_args ) ) );
		$key    = implode( ' ', $prefix );
		if ( isset( self::$materialized_commands[ $key ] ) ) {
			return;
		}

		// Find/materialize command hierarchy without invoking it.
		try {
			$runner->find_command_to_run( $pos_args, 'none' );
		} catch ( \Throwable $e ) {
			// Ignore any resolution error; child will report it properly.
			unset( $e );
		}

		self::$materialized_commands[ $key ] = true;
	}

	/**
	 * Main concurrent non-blocking event loop of the detached background worker process.
	 *
	 * Serves up to `MAX_CONCURRENT_JOBS` forked command children in parallel using
	 * backpressure-aware non-blocking client writes (so slow stdout consumers like
	 * `| less` are never timed out or killed) and finishes jobs as soon as the direct
	 * child reports completion or exits (so background grandchildren cannot hang it).
	 *
	 * @param string                $worker_dir    Worker runtime directory.
	 * @param string                $site_hash     Site hash prefix.
	 * @param string                $sock_path     Unix domain socket path.
	 * @param string                $lock_path     Lockfile path.
	 * @param resource              $lock_fp       Exclusively locked lockfile resource.
	 * @param array<string, string> $watched_paths Snapshot of watched file/dir stat fingerprints.
	 * @param Runner                $runner        Loaded WP-CLI Runner.
	 * @param string                $boot_site_gen Site invalidation generation snapshotted before WP loaded.
	 * @return void
	 */
	private static function run_worker_loop( $worker_dir, $site_hash, $sock_path, $lock_path, $lock_fp, array $watched_paths, Runner $runner, $boot_site_gen ) {
		posix_setsid();

		if ( function_exists( 'pcntl_signal' ) ) {
			pcntl_signal( SIGHUP, SIG_IGN );
			pcntl_signal( SIGPIPE, SIG_IGN );
		}

		// Close inherited STDIN/STDOUT/STDERR immediately so any parent shell pipe
		// or command substitution `$(wp ...)` receives EOF without waiting on the worker.
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged
		if ( defined( 'STDIN' ) && is_resource( STDIN ) ) {
			@fclose( STDIN );
		}
		if ( defined( 'STDOUT' ) && is_resource( STDOUT ) ) {
			@fclose( STDOUT );
		}
		if ( defined( 'STDERR' ) && is_resource( STDERR ) ) {
			@fclose( STDERR );
		}
		$devnull_in  = @fopen( '/dev/null', 'r' );
		$devnull_out = @fopen( '/dev/null', 'w' );
		$devnull_err = @fopen( '/dev/null', 'w' );
		foreach ( [ $devnull_in, $devnull_out, $devnull_err ] as $dn ) {
			if ( is_resource( $dn ) ) {
				self::$devnull_streams[] = $dn;
			}
		}

		if ( is_link( $sock_path ) || '0' === $boot_site_gen || Protocol::read_site_generation( $worker_dir, $site_hash ) !== $boot_site_gen ) {
			flock( $lock_fp, LOCK_UN );
			fclose( $lock_fp );
			@unlink( $lock_path );
			exit( 0 );
		}

		@unlink( $sock_path );
		// phpcs:enable

		$errno  = 0;
		$errstr = '';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$server = @stream_socket_server( 'unix://' . $sock_path, $errno, $errstr );
		if ( ! is_resource( $server ) ) {
			flock( $lock_fp, LOCK_UN );
			fclose( $lock_fp );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $lock_path );
			exit( 0 );
		}

		// Re-check site generation immediately after binding so an invalidation
		// racing with `stream_socket_server()` cannot leave a stale socket published.
		if ( Protocol::read_site_generation( $worker_dir, $site_hash ) !== $boot_site_gen ) {
			fclose( $server );
			// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $sock_path );
			flock( $lock_fp, LOCK_UN );
			fclose( $lock_fp );
			@unlink( $lock_path );
			// phpcs:enable
			exit( 0 );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@chmod( $sock_path, 0600 );

		$pid_path    = substr( $sock_path, 0, -5 ) . '.pid';
		$pid_str     = (string) (int) getmypid();
		$pid_tmp     = $pid_path . '.tmp.' . $pid_str;
		$pid_written = false;
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_link( $pid_path ) && ! is_link( $pid_tmp ) && false !== @file_put_contents( $pid_tmp, $pid_str ) ) {
			@chmod( $pid_tmp, 0600 );
			if ( @rename( $pid_tmp, $pid_path ) ) {
				$pid_written = true;
			} else {
				@unlink( $pid_tmp );
			}
		}
		if ( ! $pid_written ) {
			fclose( $server );
			@unlink( $sock_path );
			flock( $lock_fp, LOCK_UN );
			fclose( $lock_fp );
			@unlink( $lock_path );
			exit( 0 );
		}
		// phpcs:enable

		$cleanup = static function () use ( $sock_path, $pid_path, $lock_path, $lock_fp ) {
			self::reap_children( true );
			if ( function_exists( 'remove_all_actions' ) ) {
				remove_all_actions( 'shutdown' );
			}
			// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $sock_path );
			@unlink( $pid_path );
			if ( is_resource( $lock_fp ) ) {
				@flock( $lock_fp, LOCK_UN );
				@fclose( $lock_fp );
			}
			@unlink( $lock_path );
			foreach ( self::$devnull_streams as $dn ) {
				if ( is_resource( $dn ) ) {
					@fclose( $dn );
				}
			}
			self::$devnull_streams = [];
			// phpcs:enable
		};

		$served   = 0;
		$draining = false;

		/**
		 * Active concurrent jobs keyed by child PID.
		 *
		 * @var array<int, array{
		 *   pid: int,
		 *   client: resource|null,
		 *   out: resource|null,
		 *   err: resource|null,
		 *   report: resource|null,
		 *   report_buf: string,
		 *   write_buf: string,
		 *   client_alive: bool,
		 *   mutating_boot: bool,
		 *   exit_queued: bool,
		 *   exited: bool,
		 *   wait_status: int
		 * }> $jobs
		 */
		$jobs = [];

		while ( true ) {
			self::reap_children( false );

			if ( ( $draining || $served >= self::MAX_REQUESTS ) && empty( $jobs ) ) {
				break;
			}

			$read  = [];
			$write = [];

			if ( is_resource( $server ) && ! $draining && $served < self::MAX_REQUESTS && count( $jobs ) < self::MAX_CONCURRENT_JOBS ) {
				$read[] = $server;
			}

			foreach ( $jobs as $job ) {
				if ( $job['client_alive'] && is_resource( $job['client'] ) ) {
					$read[] = $job['client'];
					if ( '' !== $job['write_buf'] ) {
						$write[] = $job['client'];
					}
				}
				if ( strlen( $job['write_buf'] ) < self::MAX_WRITE_BUF_BYTES ) {
					if ( is_resource( $job['out'] ) ) {
						$read[] = $job['out'];
					}
					if ( is_resource( $job['err'] ) ) {
						$read[] = $job['err'];
					}
				}
				if ( is_resource( $job['report'] ) ) {
					$read[] = $job['report'];
				}
			}

			if ( empty( $read ) && empty( $write ) ) {
				break;
			}

			$except = null;
			$tv_sec = empty( $jobs ) ? self::IDLE_TIMEOUT_SECONDS : 0;
			$tv_us  = empty( $jobs ) ? 0 : 100000;

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$ready = @stream_select( $read, $write, $except, $tv_sec, $tv_us );
			if ( false === $ready ) {
				if ( empty( $jobs ) ) {
					break;
				}
				$read  = [];
				$write = [];
			} elseif ( 0 === $ready && empty( $jobs ) ) {
				break;
			}

			// 1. Accept incoming connection if server socket is ready.
			if ( is_resource( $server ) && in_array( $server, $read, true ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$client = @stream_socket_accept( $server, 0.5 );
				if ( is_resource( $client ) ) {
					stream_set_timeout( $client, 2, 0 );
					$frame = Protocol::read_frame( $client );
					if ( null === $frame ) {
						fclose( $client );
					} else {
						list( $type, $payload ) = $frame;
						if ( Protocol::FRAME_INVALIDATE === $type ) {
							$should_drain = true;
							if ( '' !== $payload ) {
								$inv = json_decode( $payload, true );
								if ( is_array( $inv ) && isset( $inv['options'] ) && is_array( $inv['options'] ) ) {
									$should_drain = false;
									foreach ( $inv['options'] as $opt_name ) {
										if ( is_string( $opt_name ) && self::is_boot_affecting_option( $opt_name ) ) {
											$should_drain = true;
											break;
										}
									}
								}
							}
							if ( $should_drain ) {
								// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
								@unlink( $sock_path );
								fclose( $server );
								$server   = null;
								$draining = true;
							}
							Protocol::write_frame( $client, Protocol::FRAME_ACK );
							fclose( $client );
						} elseif ( Protocol::FRAME_REQUEST !== $type ) {
							Protocol::write_frame( $client, Protocol::FRAME_FALLBACK, 'invalid frame' );
							fclose( $client );
						} else {
							/** @var array<string, mixed>|null $req */
							$req = json_decode( $payload, true );
							$ver = isset( $req['v'] ) && is_numeric( $req['v'] ) ? (int) $req['v'] : 0;
							if ( ! is_array( $req ) || Protocol::VERSION !== $ver || ! isset( $req['argv'] ) || ! is_array( $req['argv'] ) ) {
								Protocol::write_frame( $client, Protocol::FRAME_FALLBACK, 'invalid request' );
								fclose( $client );
							} elseif ( ! self::mtimes_unchanged( $watched_paths ) ) {
								// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
								@unlink( $sock_path );
								fclose( $server );
								$server   = null;
								$draining = true;
								Protocol::write_frame( $client, Protocol::FRAME_FALLBACK, 'files changed' );
								fclose( $client );
							} else {
								$job = self::spawn_client_job( $client, $req, $runner, $server, $lock_fp, $jobs );
								if ( null !== $job ) {
									++$served;
									$jobs[ $job['pid'] ] = $job;
								} else {
									fclose( $client );
								}
							}
						}
					}
				}
			}

			// 2. Service active jobs: non-blocking reads, writes, disconnect detection, and completion.
			foreach ( array_keys( $jobs ) as $pid ) {
				$job = $jobs[ $pid ];

				// Check for client disconnect (Ctrl-C / closed peer).
				if ( $job['client_alive'] && is_resource( $job['client'] ) && in_array( $job['client'], $read, true ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$probe = @fread( $job['client'], 1 );
					if ( false === $probe || '' === $probe ) {
						$job['client_alive'] = false;
						$job['write_buf']    = '';
						fclose( $job['client'] );
						$job['client'] = null;
						if ( function_exists( 'posix_kill' ) ) {
							posix_kill( $pid, SIGTERM );
						}
					}
				}

				// Read child stdout.
				if ( is_resource( $job['out'] ) && in_array( $job['out'], $read, true ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$chunk = @fread( $job['out'], 65536 );
					if ( false === $chunk || ( '' === $chunk && feof( $job['out'] ) ) ) {
						fclose( $job['out'] );
						$job['out'] = null;
					} elseif ( '' !== $chunk && $job['client_alive'] ) {
						$job['write_buf'] .= Protocol::encode_frame( Protocol::FRAME_STDOUT, $chunk );
					}
				}

				// Read child stderr.
				if ( is_resource( $job['err'] ) && in_array( $job['err'], $read, true ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$chunk = @fread( $job['err'], 65536 );
					if ( false === $chunk || ( '' === $chunk && feof( $job['err'] ) ) ) {
						fclose( $job['err'] );
						$job['err'] = null;
					} elseif ( '' !== $chunk && $job['client_alive'] ) {
						$job['write_buf'] .= Protocol::encode_frame( Protocol::FRAME_STDERR, $chunk );
					}
				}

				// Read child report stream.
				if ( is_resource( $job['report'] ) && in_array( $job['report'], $read, true ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$chunk = @fread( $job['report'], 65536 );
					if ( false === $chunk || ( '' === $chunk && feof( $job['report'] ) ) ) {
						fclose( $job['report'] );
						$job['report'] = null;
					} elseif ( '' !== $chunk ) {
						$job['report_buf'] .= $chunk;
					}
				}

				// Poll direct child PID without blocking so background grandchildren holding
				// inherited fds cannot hang either the client or the worker.
				if ( ! $job['exited'] ) {
					$status   = 0;
					$wait_res = pcntl_waitpid( $pid, $status, WNOHANG );
					if ( $wait_res === $pid || -1 === $wait_res ) {
						$job['exited']      = true;
						$job['wait_status'] = $status;
					}
				}

				// Finalize job once the direct child writes its newline-terminated JSON report
				// or exits (whichever comes first).
				$has_report_line = false !== strpos( $job['report_buf'], "\n" );
				if ( ! $job['exit_queued'] && ( $has_report_line || $job['exited'] || ( null === $job['out'] && null === $job['err'] && null === $job['report'] ) ) ) {
					// Drain any already-buffered bytes non-blockingly before cutting off grandchild holders.
					$drain_streams = [
						'out' => Protocol::FRAME_STDOUT,
						'err' => Protocol::FRAME_STDERR,
					];
					foreach ( $drain_streams as $key => $ftype ) {
						$stream = $job[ $key ];
						if ( is_resource( $stream ) ) {
							for ( $drain_i = 0; $drain_i < 64; $drain_i++ ) {
								// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
								$chunk = @fread( $stream, 65536 );
								if ( false === $chunk || '' === $chunk ) {
									break;
								}
								if ( $job['client_alive'] ) {
									$job['write_buf'] .= Protocol::encode_frame( $ftype, $chunk );
								}
							}
							fclose( $stream );
							$job[ $key ] = null;
						}
					}
					if ( is_resource( $job['report'] ) ) {
						for ( $drain_i = 0; $drain_i < 8; $drain_i++ ) {
							// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
							$chunk = @fread( $job['report'], 65536 );
							if ( false === $chunk || '' === $chunk ) {
								break;
							}
							$job['report_buf'] .= $chunk;
						}
						fclose( $job['report'] );
						$job['report'] = null;
					}

					$nl_pos      = strpos( $job['report_buf'], "\n" );
					$report_json = false !== $nl_pos ? substr( $job['report_buf'], 0, $nl_pos ) : $job['report_buf'];
					$decoded     = json_decode( $report_json, true );

					if ( is_array( $decoded ) && ! empty( $decoded['known_code'] ) && isset( $decoded['code'] ) && is_int( $decoded['code'] ) ) {
						$code    = $decoded['code'];
						$reasons = isset( $decoded['reasons'] ) && is_array( $decoded['reasons'] ) ? $decoded['reasons'] : [];
						if ( ! $job['exited'] ) {
							self::$pending_reap_pids[ $pid ] = true;
						}
					} else {
						if ( ! $job['exited'] ) {
							$status = 0;
							pcntl_waitpid( $pid, $status );
							$job['exited']      = true;
							$job['wait_status'] = $status;
						}
						if ( pcntl_wifexited( $job['wait_status'] ) ) {
							$code    = pcntl_wexitstatus( $job['wait_status'] );
							$reasons = is_array( $decoded ) && isset( $decoded['reasons'] ) && is_array( $decoded['reasons'] )
								? $decoded['reasons']
								: [ 'child did not report state' ];
						} else {
							$signal  = pcntl_wifsignaled( $job['wait_status'] ) ? pcntl_wtermsig( $job['wait_status'] ) : 0;
							$code    = 128 + (int) $signal;
							$reasons = [ "child terminated by signal {$signal}" ];
						}
					}

					if ( $job['mutating_boot'] && empty( $reasons ) ) {
						$reasons[] = 'boot-mutating command executed';
					}

					$changed_options = [];
					if ( is_array( $decoded ) && isset( $decoded['changed_options'] ) && is_array( $decoded['changed_options'] ) ) {
						foreach ( $decoded['changed_options'] as $opt_name ) {
							if ( is_string( $opt_name ) && '' !== $opt_name ) {
								$changed_options[] = $opt_name;
							}
						}
					}

					// CRITICAL: unlink our socket and invalidate sibling context workers BEFORE
					// queuing FRAME_EXIT so the caller's next command cannot race into a stale worker.
					if ( ! empty( $reasons ) ) {
						$draining = true;
						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						@unlink( $sock_path );
						if ( is_resource( $server ) ) {
							fclose( $server );
							$server = null;
						}
						Protocol::invalidate_site_workers( $worker_dir, $site_hash, $sock_path );
					} elseif ( ! empty( $changed_options ) ) {
						// Even if this worker did not read these options at boot, a sibling
						// profile (e.g. `--context=admin`) may have; let each peer check its own set.
						$opt_payload = json_encode( [ 'options' => $changed_options ] );
						Protocol::invalidate_site_workers( $worker_dir, $site_hash, $sock_path, is_string( $opt_payload ) ? $opt_payload : '' );
					}

					if ( $job['client_alive'] ) {
						$job['write_buf'] .= Protocol::encode_frame( Protocol::FRAME_EXIT, pack( 'N', $code ) );
					}
					$job['exit_queued'] = true;
				}

				// Flush queued frames non-blockingly whenever client socket is writable (or immediately after queuing).
				if ( $job['client_alive'] && is_resource( $job['client'] ) && '' !== $job['write_buf']
					&& ( in_array( $job['client'], $write, true ) || $job['exit_queued'] )
				) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$written = @fwrite( $job['client'], $job['write_buf'] );
					if ( false === $written || ( 0 === $written && feof( $job['client'] ) ) ) {
						$job['client_alive'] = false;
						$job['write_buf']    = '';
						fclose( $job['client'] );
						$job['client'] = null;
						if ( ! $job['exited'] && ! $job['exit_queued'] && function_exists( 'posix_kill' ) ) {
							posix_kill( $pid, SIGTERM );
						}
					} elseif ( $written > 0 ) {
						$job['write_buf'] = substr( $job['write_buf'], $written );
					}
				}

				if ( $job['exit_queued'] && ( ! $job['client_alive'] || '' === $job['write_buf'] ) ) {
					if ( is_resource( $job['client'] ) ) {
						fclose( $job['client'] );
					}
					unset( $jobs[ $pid ] );
				} else {
					$jobs[ $pid ] = $job;
				}
			}
		}

		if ( is_resource( $server ) ) {
			fclose( $server );
		}
		$cleanup();
		exit( 0 );
	}

	/**
	 * Forks a copy-on-write child for an accepted client request and returns its
	 * job descriptor for the non-blocking multiplexer loop.
	 *
	 * @param resource             $client      Connected client Unix socket.
	 * @param array<string, mixed> $req         Decoded request payload.
	 * @param Runner               $runner      Loaded WP-CLI Runner.
	 * @param resource             $server      Listening worker Unix socket.
	 * @param resource             $lock_fp     Worker lockfile stream (closed in child).
	 * @param array<int, array<string, mixed>> $active_jobs Currently active sibling jobs (closed in child).
	 * @return array{
	 *   pid: int,
	 *   client: resource|null,
	 *   out: resource|null,
	 *   err: resource|null,
	 *   report: resource|null,
	 *   report_buf: string,
	 *   write_buf: string,
	 *   client_alive: bool,
	 *   mutating_boot: bool,
	 *   exit_queued: bool,
	 *   exited: bool,
	 *   wait_status: int
	 * }|null
	 */
	private static function spawn_client_job( $client, array $req, Runner $runner, $server, $lock_fp, array $active_jobs ) {
		if ( isset( $req['pos_args'] ) && is_array( $req['pos_args'] ) ) {
			/** @var string[] $pos_args */
			$pos_args = array_values( array_filter( $req['pos_args'], 'is_string' ) );
			self::maybe_prematerialize_command( $runner, $pos_args );
		}

		$out_pair    = stream_socket_pair( STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP );
		$err_pair    = stream_socket_pair( STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP );
		$report_pair = stream_socket_pair( STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP );
		$gate_pair   = stream_socket_pair( STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP );

		if ( ! $out_pair || ! $err_pair || ! $report_pair || ! $gate_pair ) {
			foreach ( [ $out_pair, $err_pair, $report_pair, $gate_pair ] as $pair ) {
				if ( is_array( $pair ) ) {
					fclose( $pair[0] );
					fclose( $pair[1] );
				}
			}
			Protocol::write_frame( $client, Protocol::FRAME_FALLBACK, 'socket pair failed' );
			return null;
		}

		// Fork BEFORE sending FRAME_ACCEPTED, holding the child behind a 1-byte start
		// gate until the client acknowledges receipt. This preserves cold fallback if
		// `pcntl_fork()` fails AND guarantees a disconnected client never executes twice.
		$child_pid = pcntl_fork();
		if ( -1 === $child_pid ) {
			foreach ( [ $out_pair, $err_pair, $report_pair, $gate_pair ] as $pair ) {
				fclose( $pair[0] );
				fclose( $pair[1] );
			}
			Protocol::write_frame( $client, Protocol::FRAME_FALLBACK, 'fork failed' );
			return null;
		}

		if ( 0 === $child_pid ) {
			// Close worker server socket, lockfile, client socket, and all sibling job fds
			// so neither the child nor any background grandchild can inherit them.
			fclose( $server );
			fclose( $client );
			if ( is_resource( $lock_fp ) ) {
				fclose( $lock_fp );
			}
			foreach ( $active_jobs as $other_job ) {
				foreach ( [ 'client', 'out', 'err', 'report' ] as $fd_key ) {
					if ( isset( $other_job[ $fd_key ] ) && is_resource( $other_job[ $fd_key ] ) ) {
						fclose( $other_job[ $fd_key ] );
					}
				}
			}
			fclose( $out_pair[0] );
			fclose( $err_pair[0] );
			fclose( $report_pair[0] );
			fclose( $gate_pair[1] );

			// Wait for the parent's go-ahead after FRAME_ACCEPTED is flushed to the client.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$go = @fread( $gate_pair[0], 1 );
			fclose( $gate_pair[0] );
			if ( '1' !== $go ) {
				fclose( $out_pair[1] );
				fclose( $err_pair[1] );
				fclose( $report_pair[1] );
				exit( 0 );
			}

			self::run_child_command( $req, $runner, $out_pair[1], $err_pair[1], $report_pair[1] );
		}

		fclose( $out_pair[1] );
		fclose( $err_pair[1] );
		fclose( $report_pair[1] );
		fclose( $gate_pair[0] );

		$client_acked = false;
		if ( Protocol::write_frame( $client, Protocol::FRAME_ACCEPTED ) && false !== @fflush( $client ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$ack_frame    = Protocol::read_frame( $client );
			$client_acked = is_array( $ack_frame ) && Protocol::FRAME_ACK === $ack_frame[0];
		}

		if ( ! $client_acked ) {
			// Client disconnected or failed before acknowledging acceptance; closing the
			// gate aborts the child cleanly so the command cannot execute twice.
			fclose( $gate_pair[1] );
			fclose( $out_pair[0] );
			fclose( $err_pair[0] );
			fclose( $report_pair[0] );
			self::$pending_reap_pids[ $child_pid ] = true;
			return null;
		}

		// Release the child now that FRAME_ACCEPTED is safely delivered to the client.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@fwrite( $gate_pair[1], '1' );
		fclose( $gate_pair[1] );

		// Switch client socket to non-blocking with no short write timeout so slow
		// downstream readers (`wp ... | less`) apply backpressure instead of failing.
		stream_set_timeout( $client, 86400 );
		stream_set_blocking( $client, false );

		stream_set_blocking( $out_pair[0], false );
		stream_set_blocking( $err_pair[0], false );
		stream_set_blocking( $report_pair[0], false );

		return [
			'pid'           => $child_pid,
			'client'        => $client,
			'out'           => $out_pair[0],
			'err'           => $err_pair[0],
			'report'        => $report_pair[0],
			'report_buf'    => '',
			'write_buf'     => '',
			'client_alive'  => true,
			'mutating_boot' => ! empty( $req['mutating_boot'] ),
			'exit_queued'   => false,
			'exited'        => false,
			'wait_status'   => 0,
		];
	}

	/**
	 * Executes a single command inside the copy-on-write forked child process.
	 *
	 * @param array<string, mixed> $req           Request payload.
	 * @param Runner               $runner        Loaded WP-CLI Runner.
	 * @param resource             $out_stream    Write stream for stdout.
	 * @param resource             $err_stream    Write stream for stderr.
	 * @param resource             $report_stream Write stream for invalidation report JSON.
	 * @return never
	 */
	private static function run_child_command( array $req, Runner $runner, $out_stream, $err_stream, $report_stream ) {
		global $wpdb;

		putenv( 'WP_CLI_WORKER_CHILD=1' );
		WP_CLI::reset_halt_state();

		if ( isset( $req['cwd'] ) && is_string( $req['cwd'] ) && is_dir( $req['cwd'] ) ) {
			chdir( $req['cwd'] );
		}

		if ( isset( $req['shell_pipe'] ) && is_string( $req['shell_pipe'] ) ) {
			putenv( 'SHELL_PIPE=' . $req['shell_pipe'] );
		} else {
			$is_stdout_tty = ! empty( $req['is_stdout_tty'] );
			putenv( 'SHELL_PIPE=' . ( $is_stdout_tty ? '0' : '1' ) );
		}

		if ( isset( $req['columns'] ) && is_string( $req['columns'] ) && '' !== $req['columns'] ) {
			putenv( 'COLUMNS=' . $req['columns'] );
		} else {
			putenv( 'COLUMNS' );
		}

		Loggers\Base::set_streams( $out_stream, $err_stream );

		ob_start(
			static function ( $buffer ) use ( $out_stream ) {
				if ( '' !== $buffer && is_resource( $out_stream ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					@fwrite( $out_stream, $buffer );
				}
				return '';
			},
			1
		);

		$state = (object) [
			'completed_cleanly' => false,
			'uncaught_error'    => false,
		];

		// Flush removable output buffers before streams close on shutdown; stop on no
		// progress so non-removable buffers cannot spin indefinitely.
		register_shutdown_function(
			static function () use ( $out_stream, $err_stream ) {
				while ( ob_get_level() > 0 ) {
					$prev_level = ob_get_level();
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					if ( ! @ob_end_flush() || ob_get_level() >= $prev_level ) {
						// Flush flushable-but-non-removable buffers before stopping.
						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						@ob_flush();
						break;
					}
				}
				if ( is_resource( $out_stream ) ) {
					@fflush( $out_stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
				if ( is_resource( $err_stream ) ) {
					@fflush( $err_stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
		);

		if ( class_exists( '\cli\Streams' ) ) {
			// Assign protected static streams directly rather than calling `Streams::setStream()`,
			// which registers a shutdown callback that closes `$out_stream`/`$err_stream` before
			// later shutdown hooks and PHP's RSHUTDOWN output-buffer finalization complete.
			$streams_override = new class() extends Streams {
				/**
				 * @param resource $out Output stream resource.
				 * @param resource $err Error stream resource.
				 * @return void
				 */
				public static function override( $out, $err ) {
					parent::$out = $out;
					parent::$err = $err;
				}
			};
			$streams_override::override( $out_stream, $err_stream );
		}

		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'db_connect' ) ) {
			$wpdb->db_connect();
		}
		self::reset_object_cache();

		// Refresh role definitions from DB so `wp cap` / `wp role` changes are
		// immediately visible without forcing a full WordPress reload.
		if ( function_exists( 'wp_roles' ) ) {
			wp_roles()->for_site();
		}

		self::$invalidation_reasons = [];
		self::$changed_options      = [];
		self::attach_mutation_watchers();

		// Defer reporting until after all other shutdown functions (including WP/plugins)
		// have finished, then close stdout/stderr/$wpdb and emit the completion report
		// so the worker parent can reply immediately without waiting for M_SHUTDOWN.
		register_shutdown_function(
			static function () use ( $report_stream, $out_stream, $err_stream, $state ) {
				register_shutdown_function(
					static function () use ( $report_stream, $out_stream, $err_stream, $state ) {
						global $wpdb;

						while ( ob_get_level() > 0 ) {
							$prev_level = ob_get_level();
							// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
							if ( ! @ob_end_flush() || ob_get_level() >= $prev_level ) {
								// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
								@ob_flush();
								break;
							}
						}

						if ( is_resource( $err_stream ) ) {
							@fflush( $err_stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
							@fclose( $err_stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						}
						if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'close' ) ) {
							$wpdb->close();
						}

						// If a non-removable output buffer is still active, keep `$out_stream`
						// open and defer completion to child exit so PHP finalizes the buffer
						// during RSHUTDOWN without losing output.
						if ( ob_get_level() > 0 ) {
							if ( is_resource( $out_stream ) ) {
								@fflush( $out_stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
							}
							return;
						}

						if ( is_resource( $out_stream ) ) {
							@fflush( $out_stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
							@fclose( $out_stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						}

						$fatal_types = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;
						$last_error  = error_get_last();
						$had_fatal   = is_array( $last_error ) && (bool) ( $last_error['type'] & $fatal_types );

						$known_code = false;
						$code       = 0;

						if ( ! $had_fatal ) {
							$halt_code = WP_CLI::get_last_exit_code();
							if ( null !== $halt_code ) {
								$known_code = true;
								$code       = $halt_code;
							} elseif ( $state->uncaught_error ) {
								$known_code = true;
								$code       = 1;
							} elseif ( $state->completed_cleanly ) {
								$known_code = true;
							}
						}

						$payload = (string) json_encode(
							[
								'known_code'      => $known_code,
								'code'            => $code,
								'reasons'         => array_values( array_unique( self::$invalidation_reasons ) ),
								'changed_options' => array_keys( self::$changed_options ),
							]
						);

						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						@fwrite( $report_stream, $payload . "\n" );
						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						@fflush( $report_stream );
						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						@fclose( $report_stream );
					}
				);
			}
		);

		/** @var string[] $raw_argv */
		$raw_argv = $req['argv'];
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- PHP CLI superglobal.
		$GLOBALS['argv'] = $raw_argv;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- PHP CLI superglobal.
		$GLOBALS['argc'] = count( $raw_argv );

		try {
			list( $args, $assoc_args, $runtime_config ) = WP_CLI::get_configurator()->parse_args( array_slice( $raw_argv, 1 ) );

			$runner->prepare_for_worker_command( $args, $assoc_args, $runtime_config );

			if ( isset( $req['user'] ) && is_string( $req['user'] ) && '' !== $req['user'] ) {
				$user = ( new Fetchers\User() )->get_check( $req['user'] );
				wp_set_current_user( $user->ID );
			}

			$runner->run_command( $args, $assoc_args, [ 'back_compat_conversions' => true ] );
			$state->completed_cleanly = true;
		} catch ( \Throwable $e ) {
			$state->uncaught_error = true;
			if ( is_resource( $err_stream ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				@fwrite( $err_stream, 'Error: ' . $e->getMessage() . "\n" );
			}
			exit( 1 );
		}

		exit( 0 );
	}

	/**
	 * Flushes the in-memory WordPress object cache so the forked command always
	 * reads fresh state from the database.
	 *
	 * @return void
	 */
	private static function reset_object_cache() {
		if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
			return;
		}

		if ( ! wp_using_ext_object_cache() ) {
			wp_cache_flush();
			return;
		}

		if ( function_exists( 'wp_cache_supports' ) && function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
			return;
		}

		wp_cache_init();
		wp_start_object_cache();
	}

	/**
	 * Hooks WordPress actions that signal boot-time state changes.
	 *
	 * @return void
	 */
	private static function attach_mutation_watchers() {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}

		$option_changed = static function ( $option ) {
			if ( ! is_string( $option ) || self::is_ignored_option( $option ) ) {
				return;
			}
			self::$changed_options[ $option ] = true;
			if ( self::is_boot_affecting_option( $option ) ) {
				self::$invalidation_reasons[] = "option `{$option}` changed";
			}
		};

		foreach ( [ 'added_option', 'updated_option', 'deleted_option' ] as $hook ) {
			add_action( $hook, $option_changed );
		}

		$site_option_changed = static function ( $option ) {
			if ( is_string( $option ) && ! self::is_ignored_option( $option ) ) {
				self::$invalidation_reasons[] = "site option `{$option}` changed";
			}
		};

		foreach ( [ 'add_site_option', 'update_site_option', 'delete_site_option' ] as $hook ) {
			add_action( $hook, $site_option_changed );
		}

		$events = [
			'activated_plugin'           => 'a plugin was activated',
			'deactivated_plugin'         => 'a plugin was deactivated',
			'deleted_plugin'             => 'a plugin was deleted',
			'switch_theme'               => 'the theme was switched',
			'deleted_theme'              => 'a theme was deleted',
			'upgrader_process_complete'  => 'files were installed or updated',
			'_core_updated_successfully' => 'WordPress was updated',
		];

		foreach ( $events as $hook => $reason ) {
			add_action(
				$hook,
				static function () use ( $reason ) {
					self::$invalidation_reasons[] = $reason;
				}
			);
		}
	}

	/**
	 * Checks whether modifying `$option` could invalidate WordPress's booted memory state.
	 *
	 * Because every forked child starts with a flushed object cache, updates to
	 * options that were never read during WordPress bootstrap (and are not core
	 * boot-critical options) are immediately visible to subsequent commands without
	 * reloading WordPress.
	 *
	 * @param string $option Option name.
	 * @return bool
	 */
	private static function is_boot_affecting_option( $option ) {
		if ( self::is_ignored_option( $option ) ) {
			return false;
		}

		// Conservative fallback on WordPress < 6.1 where the generic `pre_option` filter is absent.
		if ( empty( self::$boot_read_options ) ) {
			return ! (
				0 === strpos( $option, '_transient_' )
				|| 0 === strpos( $option, '_site_transient_' )
				|| '_children' === substr( $option, -9 )
			);
		}

		if ( isset( self::CRITICAL_BOOT_OPTIONS[ $option ] )
			|| 0 === strpos( $option, 'theme_mods_' )
			|| 0 === strpos( $option, 'widget_' )
		) {
			return true;
		}

		return isset( self::$boot_read_options[ $option ] );
	}

	/**
	 * Checks whether an option change can be safely observed via cache flush
	 * and `wp_roles()->for_site()` without reloading WordPress.
	 *
	 * @param string $option Option name.
	 * @return bool
	 */
	private static function is_ignored_option( $option ) {
		global $wpdb;

		if ( isset( $wpdb->prefix ) && is_string( $wpdb->prefix ) && $wpdb->prefix . 'user_roles' === $option ) {
			return true;
		}

		return in_array( $option, self::IGNORED_OPTIONS, true );
	}

	/**
	 * Detects whether the current process inherited advisory-locked file descriptors
	 * (e.g. `flock -n lockfile wp ...`) from its caller so we avoid spawning a
	 * background worker that would hold them open after the caller exits.
	 *
	 * @return bool
	 */
	private static function has_inherited_extra_fds() {
		$fd_dir = '/proc/self/fd';
		if ( ! is_dir( $fd_dir ) || ! is_readable( $fd_dir ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$dh = @opendir( $fd_dir );
		if ( false === $dh ) {
			return false;
		}

		$found = false;
		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
		while ( false !== ( $entry = readdir( $dh ) ) ) {
			if ( ! ctype_digit( $entry ) || (int) $entry <= 2 ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$info = @file_get_contents( '/proc/self/fdinfo/' . $entry );
			if ( is_string( $info ) && false !== strpos( $info, "\nlock:" ) ) {
				$found = true;
				break;
			}
		}
		closedir( $dh );

		return $found;
	}

	/**
	 * Computes a compact stat fingerprint (`mtime:ctime:size:ino`) for `$path`
	 * so even same-second edits that alter file size, inode, or ctime invalidate.
	 *
	 * @param string $path File or directory path.
	 * @return string
	 */
	private static function stat_fingerprint( $path ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$st = @stat( $path );
		if ( ! is_array( $st ) ) {
			return 'missing';
		}

		return $st['mtime'] . ':' . $st['ctime'] . ':' . $st['size'] . ':' . $st['ino'];
	}

	/**
	 * Snapshots stat fingerprints of key site configuration, drop-in directory,
	 * plugin, mu-plugin, theme, and included site PHP files so the worker detects
	 * on-disk additions or edits between invocations.
	 *
	 * @param string $wp_root   WordPress root directory.
	 * @param string $wp_config Path to `wp-config.php`.
	 * @param string $cwd       Original working directory.
	 * @return array<string, string> Map of path => stat fingerprint.
	 */
	private static function collect_watched_mtimes( $wp_root, $wp_config, $cwd ) {
		$paths = [
			$wp_config,
			$wp_root . '/wp-includes/version.php',
		];

		$watch_prefixes = [];
		$real_wp        = realpath( $wp_root );
		if ( false !== $real_wp ) {
			$watch_prefixes[] = rtrim( $real_wp, '/' ) . '/';
		}
		$cfg_dir = dirname( $wp_config );
		if ( '' !== $cfg_dir && '.' !== $cfg_dir ) {
			$real_cfg_dir     = realpath( $cfg_dir );
			$watch_prefixes[] = rtrim( false !== $real_cfg_dir ? $real_cfg_dir : $cfg_dir, '/' ) . '/';
		}

		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$paths[] = WP_PLUGIN_DIR;
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			$paths[] = WPMU_PLUGIN_DIR;
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			// Watch WP_CONTENT_DIR itself so newly added drop-ins (object-cache.php, db.php) invalidate.
			$paths[]          = WP_CONTENT_DIR;
			$paths[]          = WP_CONTENT_DIR . '/themes';
			$real_content     = realpath( WP_CONTENT_DIR );
			$watch_prefixes[] = rtrim( false !== $real_content ? $real_content : WP_CONTENT_DIR, '/' ) . '/';
		}

		// Watch every included PHP file inside wp-content, wp-config directory, or site root
		// (skipping core wp-includes/wp-admin static files unless needed; wp-includes/version.php is already watched).
		$core_includes = ( false !== $real_wp ? rtrim( $real_wp, '/' ) : rtrim( $wp_root, '/' ) ) . '/wp-includes/';
		$core_admin    = ( false !== $real_wp ? rtrim( $real_wp, '/' ) : rtrim( $wp_root, '/' ) ) . '/wp-admin/';
		foreach ( get_included_files() as $inc ) {
			if ( 0 === strpos( $inc, $core_includes ) || 0 === strpos( $inc, $core_admin ) ) {
				continue;
			}
			foreach ( $watch_prefixes as $prefix ) {
				if ( 0 === strpos( $inc, $prefix ) ) {
					$paths[] = $inc;
					break;
				}
			}
		}

		if ( function_exists( 'wp_get_active_and_valid_plugins' ) ) {
			foreach ( (array) wp_get_active_and_valid_plugins() as $plugin_file ) {
				if ( is_string( $plugin_file ) ) {
					$paths[] = $plugin_file;
				}
			}
		}

		if ( function_exists( 'get_stylesheet_directory' ) ) {
			$theme_functions = get_stylesheet_directory() . '/functions.php';
			if ( is_file( $theme_functions ) ) {
				$paths[] = $theme_functions;
			}
		}

		if ( function_exists( 'get_template_directory' ) ) {
			$parent_functions = get_template_directory() . '/functions.php';
			if ( is_file( $parent_functions ) ) {
				$paths[] = $parent_functions;
			}
		}

		$yml = $cwd . '/wp-cli.yml';
		if ( is_file( $yml ) ) {
			$paths[] = $yml;
		}

		$fingerprints = [];
		foreach ( array_unique( $paths ) as $path ) {
			$fingerprints[ $path ] = self::stat_fingerprint( $path );
		}

		return $fingerprints;
	}

	/**
	 * Verifies that none of the watched files or directories have changed on disk.
	 *
	 * @param array<string, string> $watched_paths Map of path => recorded stat fingerprint.
	 * @return bool
	 */
	private static function mtimes_unchanged( array $watched_paths ) {
		clearstatcache();
		foreach ( $watched_paths as $path => $expected_fp ) {
			if ( self::stat_fingerprint( $path ) !== $expected_fp ) {
				return false;
			}
		}

		return true;
	}
}
