<?php

namespace WP_CLI\Worker;

/**
 * Lightweight binary wire protocol, eligibility checks, and context hashing
 * shared between the thin WP-CLI worker client (`php -n`) and the persistent
 * copy-on-write fork worker server.
 *
 * Intentionally has zero external dependencies so it can be required directly
 * before Composer or WordPress autoloaders are initialized.
 *
 * @package WP_CLI\Worker
 */
final class Protocol {

	/**
	 * Wire protocol version.
	 */
	const VERSION = 2;

	/**
	 * Frame types (1-byte ASCII tag followed by 4-byte unsigned big-endian length).
	 */
	const FRAME_REQUEST    = 'R';
	const FRAME_ACCEPTED   = 'C';
	const FRAME_STDOUT     = 'O';
	const FRAME_STDERR     = 'E';
	const FRAME_EXIT       = 'X';
	const FRAME_FALLBACK   = 'F';
	const FRAME_INVALIDATE = 'K';
	const FRAME_ACK        = 'A';

	/**
	 * Top-level commands that always run in their own cold process.
	 *
	 * @var array<string, true>
	 */
	const ISOLATED_COMMANDS = [
		'admin'            => true,
		'batch'            => true,
		'cli'              => true,
		'config'           => true,
		'db'               => true,
		'dist-archive'     => true,
		'doctor'           => true,
		'eval'             => true,
		'eval-file'        => true,
		'export'           => true,
		'find'             => true,
		'help'             => true,
		'i18n'             => true,
		'import'           => true,
		'maintenance-mode' => true,
		'media'            => true,
		'package'          => true,
		'profile'          => true,
		'scaffold'         => true,
		'server'           => true,
		'shell'            => true,
	];

	/**
	 * Top-level commands whose execution invalidates site workers even if run
	 * in an isolated cold process (e.g., direct DB or core changes).
	 *
	 * @var array<string, true>
	 */
	const INVALIDATING_ISOLATED_COMMANDS = [
		'config'           => true,
		'core'             => true,
		'db'               => true,
		'import'           => true,
		'maintenance-mode' => true,
		'package'          => true,
	];

	/**
	 * Global flags that force a cold invocation when specified on the command line.
	 *
	 * @var array<string, true>
	 */
	const DISQUALIFYING_FLAGS = [
		'alias'         => true,
		'exec'          => true,
		'help'          => true,
		'http'          => true,
		'info'          => true,
		'prompt'        => true,
		'require'       => true,
		'skip-packages' => true,
		'ssh'           => true,
		'version'       => true,
	];

	/**
	 * Global flags that take a value when separated by whitespace (`--flag val`).
	 *
	 * @var array<string, true>
	 */
	const GLOBAL_VALUE_FLAGS = [
		'alias'        => true,
		'blog'         => true,
		'context'      => true,
		'debug'        => true,
		'exec'         => true,
		'http'         => true,
		'locale'       => true,
		'path'         => true,
		'require'      => true,
		'skip-plugins' => true,
		'skip-themes'  => true,
		'ssh'          => true,
		'url'          => true,
		'user'         => true,
	];

	/**
	 * Commands that always mutate boot-time state (options, roles, plugins, themes,
	 * rewrite rules, etc.) so a cold invocation should not pre-fork a worker before
	 * running them, and a worker running them must invalidate after completion.
	 *
	 * @param string[] $pos_args Positional CLI arguments.
	 * @return bool
	 */
	public static function is_mutating_boot_command( array $pos_args ) {
		if ( empty( $pos_args ) ) {
			return false;
		}

		$cmd = $pos_args[0];
		$sub = isset( $pos_args[1] ) ? $pos_args[1] : '';

		if ( in_array( $cmd, [ 'search-replace', 'language', 'site', 'super-admin', 'widget', 'sidebar', 'menu' ], true ) ) {
			return true;
		}

		if ( 'plugin' === $cmd && in_array( $sub, [ 'activate', 'deactivate', 'toggle', 'install', 'update', 'delete', 'uninstall', 'auto-updates' ], true ) ) {
			return true;
		}

		if ( 'theme' === $cmd && in_array( $sub, [ 'activate', 'install', 'update', 'delete', 'enable', 'disable', 'mod', 'auto-updates' ], true ) ) {
			return true;
		}

		if ( 'rewrite' === $cmd && in_array( $sub, [ 'flush', 'structure' ], true ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Checks whether a command is eligible to run inside a fork worker.
	 *
	 * @param string[] $pos_args Positional CLI arguments.
	 * @return bool
	 */
	public static function is_eligible_command( array $pos_args ) {
		if ( empty( $pos_args ) ) {
			return false;
		}

		$cmd  = $pos_args[0];
		$sub  = isset( $pos_args[1] ) ? $pos_args[1] : '';
		$sub2 = isset( $pos_args[2] ) ? $pos_args[2] : '';

		if ( array_key_exists( $cmd, self::ISOLATED_COMMANDS ) ) {
			return false;
		}

		if ( 'core' === $cmd ) {
			return 'version' === $sub;
		}

		// `wp cron event run` defines `DOING_CRON` before WordPress loads.
		if ( 'cron' === $cmd && 'event' === $sub && 'run' === $sub2 ) {
			return false;
		}

		// Interactive editor commands require direct TTY access.
		if ( 'post' === $cmd && 'edit' === $sub ) {
			return false;
		}

		// Legacy aliases that rewrite to isolated commands.
		if ( 'checksum' === $cmd ) {
			return false;
		}

		return true;
	}

	/**
	 * Checks whether the current environment disables the opt-in fork worker.
	 *
	 * The fork worker is opt-in via `WP_CLI_ENABLE_WORKER=1` and can always be
	 * explicitly overridden with `WP_CLI_DISABLE_WORKER=1`.
	 *
	 * @return bool
	 */
	public static function is_disabled_by_env() {
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			return true;
		}

		if ( ! getenv( 'WP_CLI_ENABLE_WORKER' ) ) {
			return true;
		}

		if ( getenv( 'WP_CLI_DISABLE_WORKER' )
			|| getenv( 'WP_CLI_WORKER_CHILD' )
			|| getenv( 'WP_CLI_BATCH_WORKER' )
			|| getenv( 'WP_CLI_EARLY_REQUIRE' )
			|| getenv( 'WP_CLI_SSH_RUN' )
			|| getenv( 'WP_CLI_RUNTIME_ALIAS' )
		) {
			return true;
		}

		return false;
	}

	/**
	 * Resolves the effective numeric UID of the invoking process cleanly across
	 * both full PHP (`ext-posix`) and minimal `php -n` invocations (via
	 * `WP_CLI_CALLER_UID` exported by `bin/wp`).
	 *
	 * @return int
	 */
	private static function current_uid() {
		if ( function_exists( 'posix_geteuid' ) ) {
			return posix_geteuid();
		}

		// On Linux, `/proc/self` is owned by the process's effective UID even
		// under `php -n` without `ext-posix` and avoids spawning `id -u` in `bin/wp`.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$proc_stat = @stat( '/proc/self' );
		if ( is_array( $proc_stat ) && isset( $proc_stat['uid'] ) ) {
			return (int) $proc_stat['uid'];
		}

		$env_uid = getenv( 'WP_CLI_CALLER_UID' );
		if ( is_string( $env_uid ) && '' !== $env_uid && 1 === preg_match( '/^[0-9]+$/', $env_uid ) ) {
			return (int) $env_uid;
		}

		return (int) getmyuid();
	}

	/**
	 * Resolves the private per-user directory holding worker sockets and PID files.
	 *
	 * Uses `WP_CLI_WORKER_DIR`, `XDG_RUNTIME_DIR`, or `${TMPDIR:-/tmp}` (matching
	 * `bin/wp` rather than `sys_temp_dir` php.ini so `-n` clients and full PHP
	 * servers always agree), while keeping total socket paths under `UNIX_PATH_MAX`.
	 *
	 * @return string
	 */
	public static function get_worker_dir() {
		$uid     = self::current_uid();
		$env_dir = getenv( 'WP_CLI_WORKER_DIR' );
		if ( is_string( $env_dir ) && '' !== $env_dir ) {
			$candidate = rtrim( $env_dir, '/\\' );
		} else {
			$xdg_runtime = getenv( 'XDG_RUNTIME_DIR' );
			if ( is_string( $xdg_runtime ) && '' !== $xdg_runtime && is_dir( $xdg_runtime ) && is_writable( $xdg_runtime ) ) {
				$candidate = rtrim( $xdg_runtime, '/\\' ) . '/wp-cli-workers';
			} else {
				$tmpdir    = getenv( 'TMPDIR' );
				$base_tmp  = ( is_string( $tmpdir ) && '' !== $tmpdir ) ? rtrim( $tmpdir, '/\\' ) : '/tmp';
				$candidate = $base_tmp . '/wp-cli-workers-' . (string) $uid;
			}
		}

		// Socket filename is `<12>-<12>.sock` (30 bytes) plus `/`: require <= 100 bytes total.
		if ( strlen( $candidate ) <= 68 ) {
			return $candidate;
		}

		return '/tmp/wpcw-' . (string) $uid . '-' . substr( hash( 'sha256', $candidate ), 0, 8 );
	}

	/**
	 * Verifies that `$dir` exists, is not a symlink, is owned by the current
	 * effective user, and is not accessible to group or other users (`0700`).
	 *
	 * @param string $dir Candidate worker runtime directory.
	 * @return bool
	 */
	public static function verify_secure_worker_dir( $dir ) {
		if ( '' === $dir ) {
			return false;
		}

		clearstatcache( true, $dir );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$st = @lstat( $dir );
		if ( ! is_array( $st ) ) {
			return false;
		}

		// Must be an actual directory (not a symlink).
		if ( ( $st['mode'] & 0170000 ) !== 0040000 ) {
			return false;
		}

		$euid = self::current_uid();
		if ( (int) $st['uid'] !== $euid ) {
			return false;
		}

		if ( ( $st['mode'] & 0077 ) !== 0 ) {
			return false;
		}

		return true;
	}

	/**
	 * Verifies that `$sock_path` is a non-symlink socket owned by the current effective user.
	 *
	 * @param string $sock_path Socket path.
	 * @return bool
	 */
	public static function verify_secure_socket( $sock_path ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$st = @lstat( $sock_path );
		if ( ! is_array( $st ) ) {
			return false;
		}

		// S_IFSOCK = 0140000.
		if ( ( $st['mode'] & 0170000 ) !== 0140000 ) {
			return false;
		}

		$euid = self::current_uid();
		return (int) $st['uid'] === $euid;
	}

	/**
	 * Deduces the effective WP-CLI execution context matching `WP_CLI\Context\Auto`
	 * and `WP_CLI\Context\Admin::get_fake_admin_page()`.
	 *
	 * @param string[] $pos_args         Positional CLI arguments.
	 * @param string   $explicit_context Explicit `--context` value, or 'auto'.
	 * @return string|null Context profile key, or null if unsupported.
	 */
	public static function deduce_context( array $pos_args, $explicit_context = 'auto' ) {
		$cmd = isset( $pos_args[0] ) ? $pos_args[0] : '';

		if ( 'cli' === $explicit_context ) {
			return 'cli';
		}

		if ( 'admin' === $explicit_context ) {
			if ( 'plugin' === $cmd ) {
				return 'admin:plugins';
			}
			if ( 'theme' === $cmd ) {
				return 'admin:themes';
			}
			return 'admin';
		}

		if ( '' !== $explicit_context && 'auto' !== $explicit_context ) {
			return null;
		}

		if ( 'plugin' === $cmd ) {
			return 'admin:plugins';
		}

		if ( 'theme' === $cmd ) {
			return 'admin:themes';
		}

		return 'cli';
	}

	/**
	 * Computes a deterministic fingerprint of the caller's environment variables
	 * (excluding volatile per-invocation shell/launcher metadata) so env-driven
	 * `wp-config.php` settings never cross-contaminate workers.
	 *
	 * @return string 16-char hex digest.
	 */
	public static function env_signature() {
		$env = getenv();
		if ( ! is_array( $env ) || empty( $env ) ) {
			return 'empty';
		}

		static $volatile = [
			'_'                         => true,
			'BEHAT_STEP_LINE'           => true,
			'COLUMNS'                   => true,
			'COMPOSER_RUNTIME_BIN_DIR'  => true,
			'OLDPWD'                    => true,
			'PWD'                       => true,
			'SHELL_PIPE'                => true,
			'SHLVL'                     => true,
			'WP_CLI_BIN_SELF'           => true,
			'WP_CLI_CALLER_UID'         => true,
			'WP_CLI_OPCACHE_RESTARTED'  => true,
			'WP_CLI_PHP_USED'           => true,
			'WP_CLI_SKIP_WORKER_CLIENT' => true,
			'WP_CLI_WORKER_CHILD'       => true,
		];

		$filtered = [];
		foreach ( $env as $k => $v ) {
			if ( isset( $volatile[ $k ] ) ) {
				continue;
			}
			$filtered[ $k ] = $v;
		}
		ksort( $filtered );

		$buf = '';
		foreach ( $filtered as $k => $v ) {
			$buf .= $k . '=' . $v . "\0";
		}

		return substr( hash( 'sha256', $buf ), 0, 16 );
	}

	/**
	 * Computes the short site hash identifying a WordPress installation root.
	 *
	 * @param string $wp_root Real path to WordPress ABSPATH (without trailing slash).
	 * @return string 12-char hex hash.
	 */
	public static function site_hash( $wp_root ) {
		return substr( hash( 'sha256', rtrim( $wp_root, '/' ) ), 0, 12 );
	}

	/**
	 * Computes the full socket path for a parsed worker context.
	 *
	 * @param string $worker_dir Worker runtime directory.
	 * @param array{
	 *   raw_argv: string[],
	 *   cwd: string,
	 *   wp_root: string,
	 *   wp_config: string,
	 *   wp_cli_root: string,
	 *   php_binary: string,
	 *   context: string,
	 *   url: string,
	 *   locale: string,
	 *   skip_plugins: string,
	 *   skip_themes: string,
	 *   assume_https: string,
	 *   allow_root: string,
	 *   config_sig: string,
	 *   env_sig: string,
	 *   user: string|null,
	 *   quiet: bool,
	 *   color: string,
	 *   debug: bool|string,
	 *   pos_args: string[]
	 * } $ctx Parsed context from `parse_cli_context()`.
	 * @return string Full socket path.
	 */
	public static function socket_path( $worker_dir, array $ctx ) {
		$site_hash = self::site_hash( $ctx['wp_root'] );
		$wp_cli_id = $ctx['wp_cli_root'];
		if ( 0 === strpos( $wp_cli_id, 'phar://' ) && defined( 'WP_CLI_PHAR_PATH' ) ) {
			$wp_cli_id = WP_CLI_PHAR_PATH;
		}
		$debug_key    = is_string( $ctx['debug'] ) ? $ctx['debug'] : ( $ctx['debug'] ? '1' : '0' );
		$profile_data = implode(
			"\0",
			[
				(string) self::VERSION,
				$ctx['wp_root'],
				$ctx['wp_config'],
				$wp_cli_id,
				$ctx['php_binary'],
				$ctx['context'],
				$ctx['url'],
				$ctx['locale'],
				$ctx['skip_plugins'],
				$ctx['skip_themes'],
				$ctx['assume_https'],
				$ctx['allow_root'],
				null !== $ctx['user'] ? $ctx['user'] : '',
				$debug_key,
				$ctx['config_sig'],
				$ctx['env_sig'],
			]
		);
		$profile_hash = substr( hash( 'sha256', $profile_data ), 0, 12 );

		return $worker_dir . '/' . $site_hash . '-' . $profile_hash . '.sock';
	}

	/**
	 * Locates the WordPress root directory and `wp-config.php` for a given working
	 * directory and optional `--path` flag without loading WordPress or YAML.
	 *
	 * Honors `WP_CONFIG_PATH` to match `WP_CLI\Utils\locate_wp_config()`.
	 *
	 * @param string $cwd      Current working directory.
	 * @param string $path_arg Optional `--path` argument.
	 * @return array{wp_root: string, wp_config: string}|null
	 */
	public static function locate_wordpress( $cwd, $path_arg = '' ) {
		if ( '' !== $path_arg ) {
			$candidate = '/' === $path_arg[0] ? $path_arg : $cwd . '/' . $path_arg;
		} else {
			$candidate = $cwd;
		}

		$resolved = realpath( $candidate );
		if ( false === $resolved || ! is_dir( $resolved ) ) {
			return null;
		}

		if ( ! is_file( $resolved . '/wp-includes/version.php' ) ) {
			return null;
		}

		$env_config = getenv( 'WP_CONFIG_PATH' );
		if ( is_string( $env_config ) && '' !== $env_config ) {
			$resolved_cfg = realpath( $env_config );
			if ( false === $resolved_cfg || ! is_file( $resolved_cfg ) ) {
				return null;
			}
			$wp_config = $resolved_cfg;
		} elseif ( is_file( $resolved . '/wp-config.php' ) ) {
			$wp_config = $resolved . '/wp-config.php';
		} elseif ( is_file( dirname( $resolved ) . '/wp-config.php' ) && ! is_file( dirname( $resolved ) . '/wp-settings.php' ) ) {
			$wp_config = dirname( $resolved ) . '/wp-config.php';
		} else {
			return null;
		}

		return [
			'wp_root'   => $resolved,
			'wp_config' => $wp_config,
		];
	}

	/**
	 * Computes a lightweight signature of all WP-CLI config files visible from `$cwd`.
	 *
	 * @param string $cwd Current working directory.
	 * @return string|null Signature string, or null if a config file uses YAML `inherit:`.
	 */
	public static function config_signature( $cwd ) {
		$files = [];

		// System config.
		if ( is_readable( '/etc/wp-cli/config.yml' ) ) {
			$files[] = '/etc/wp-cli/config.yml';
		}

		// Global config.
		$env_cfg = getenv( 'WP_CLI_CONFIG_PATH' );
		if ( is_string( $env_cfg ) && '' !== $env_cfg ) {
			if ( is_readable( $env_cfg ) ) {
				$files[] = $env_cfg;
			}
		} else {
			$home = getenv( 'HOME' );
			if ( is_string( $home ) && '' !== $home && is_readable( $home . '/.wp-cli/config.yml' ) ) {
				$files[] = $home . '/.wp-cli/config.yml';
			}
		}

		// Project config (walk up from $cwd, mirroring WP_CLI\Utils\find_file_upward()).
		$dir = realpath( $cwd );
		if ( false !== $dir ) {
			while ( true ) {
				if ( is_readable( $dir . '/wp-cli.local.yml' ) ) {
					$files[] = $dir . '/wp-cli.local.yml';
					break;
				}
				if ( is_readable( $dir . '/wp-cli.yml' ) ) {
					$files[] = $dir . '/wp-cli.yml';
					break;
				}
				$parent = dirname( $dir );
				if ( $parent === $dir ) {
					break;
				}
				$dir = $parent;
			}
		}

		if ( empty( $files ) ) {
			return 'none';
		}

		$parts = [];
		foreach ( $files as $file ) {
			$real = realpath( $file );
			$path = false !== $real ? $real : $file;
			// If a config file uses YAML `inherit:` (unquoted or quoted), conservatively skip
			// the worker so changes in inherited files (e.g. `path:` in `base.yml`) can never become stale.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$contents = @file_get_contents( $path );
			if ( false === $contents || 1 === preg_match( '/^\s*(?:inherit|\'inherit\'|"inherit")\s*:/m', $contents ) ) {
				return null;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$mtime = (string) @filemtime( $path );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$size    = (string) @filesize( $path );
			$parts[] = $path . ':' . $mtime . ':' . $size;
		}

		return implode( '|', $parts );
	}

	/**
	 * Parses CLI argv into a worker context descriptor, or returns null if the
	 * invocation is not eligible for worker dispatch.
	 *
	 * @param string[] $raw_argv    Full `$argv` including script name at index 0.
	 * @param string   $cwd         Working directory.
	 * @param string   $wp_cli_root WP-CLI root directory.
	 * @param string   $php_binary  PHP binary path.
	 * @return array{
	 *   raw_argv: string[],
	 *   cwd: string,
	 *   wp_root: string,
	 *   wp_config: string,
	 *   wp_cli_root: string,
	 *   php_binary: string,
	 *   context: string,
	 *   url: string,
	 *   locale: string,
	 *   skip_plugins: string,
	 *   skip_themes: string,
	 *   assume_https: string,
	 *   allow_root: string,
	 *   config_sig: string,
	 *   env_sig: string,
	 *   user: string|null,
	 *   quiet: bool,
	 *   color: string,
	 *   debug: bool|string,
	 *   pos_args: string[]
	 * }|null
	 */
	public static function parse_cli_context( array $raw_argv, $cwd, $wp_cli_root, $php_binary ) {
		if ( self::is_disabled_by_env() ) {
			return null;
		}

		$tokens = array_slice( $raw_argv, 1 );
		if ( empty( $tokens ) ) {
			return null;
		}

		// Leading @alias is never handled by local worker.
		if ( '' !== $tokens[0] && '@' === $tokens[0][0] ) {
			return null;
		}

		$pos_args     = [];
		$path_arg     = '';
		$url          = '';
		$blog         = '';
		$locale       = '';
		$skip_plugins = '';
		$skip_themes  = '';
		$context_flag = 'auto';
		$assume_https = '0';
		$allow_root   = '0';
		$user         = null;
		$quiet        = false;
		$color        = 'auto';
		$debug        = false;

		$count = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$tok = (string) $tokens[ $i ];

			// Explicit stdin sentinel '-' requires raw STDIN streaming -> run cold.
			if ( '-' === $tok ) {
				return null;
			}

			if ( '--' === $tok ) {
				for ( $j = $i + 1; $j < $count; $j++ ) {
					$pos_args[] = (string) $tokens[ $j ];
				}
				break;
			}

			if ( 0 !== strpos( $tok, '--' ) ) {
				$pos_args[] = $tok;
				continue;
			}

			$eq_pos = strpos( $tok, '=' );
			if ( false !== $eq_pos ) {
				$key     = substr( $tok, 2, $eq_pos - 2 );
				$val     = substr( $tok, $eq_pos + 1 );
				$has_val = true;
			} else {
				$key     = substr( $tok, 2 );
				$val     = true;
				$has_val = false;
			}

			if ( 0 === strpos( $key, 'no-' ) ) {
				$neg_key = substr( $key, 3 );
				if ( 'color' === $neg_key ) {
					$color = '0';
					continue;
				}
				if ( 'quiet' === $neg_key ) {
					$quiet = false;
					continue;
				}
				if ( 'debug' === $neg_key ) {
					$debug = false;
					continue;
				}
				if ( 'skip-plugins' === $neg_key ) {
					$skip_plugins = '0';
					continue;
				}
				if ( 'skip-themes' === $neg_key ) {
					$skip_themes = '0';
					continue;
				}
				if ( 'assume-https' === $neg_key ) {
					$assume_https = '0';
					continue;
				}
				if ( 'allow-root' === $neg_key ) {
					$allow_root = '0';
					continue;
				}
			}

			if ( array_key_exists( $key, self::DISQUALIFYING_FLAGS ) ) {
				return null;
			}

			if ( 'path' === $key ) {
				if ( ! $has_val && ( $i + 1 ) < $count && 0 !== strpos( (string) $tokens[ $i + 1 ], '--' ) ) {
					$val = (string) $tokens[ ++$i ];
				}
				$path_arg = is_string( $val ) ? $val : '';
			} elseif ( 'url' === $key ) {
				if ( ! $has_val && ( $i + 1 ) < $count && 0 !== strpos( (string) $tokens[ $i + 1 ], '--' ) ) {
					$val = (string) $tokens[ ++$i ];
				}
				$url = is_string( $val ) ? $val : '';
			} elseif ( 'blog' === $key ) {
				if ( ! $has_val && ( $i + 1 ) < $count && 0 !== strpos( (string) $tokens[ $i + 1 ], '--' ) ) {
					$val = (string) $tokens[ ++$i ];
				}
				$blog = is_string( $val ) ? $val : '';
			} elseif ( 'locale' === $key ) {
				if ( ! $has_val && ( $i + 1 ) < $count && 0 !== strpos( (string) $tokens[ $i + 1 ], '--' ) ) {
					$val = (string) $tokens[ ++$i ];
				}
				$locale = is_string( $val ) ? $val : '';
			} elseif ( 'skip-plugins' === $key ) {
				$skip_plugins = is_string( $val ) ? $val : '1';
			} elseif ( 'skip-themes' === $key ) {
				$skip_themes = is_string( $val ) ? $val : '1';
			} elseif ( 'context' === $key ) {
				if ( ! $has_val && ( $i + 1 ) < $count && 0 !== strpos( (string) $tokens[ $i + 1 ], '--' ) ) {
					$val = (string) $tokens[ ++$i ];
				}
				$context_flag = is_string( $val ) ? $val : 'auto';
			} elseif ( 'assume-https' === $key ) {
				$assume_https = '1';
			} elseif ( 'allow-root' === $key ) {
				$allow_root = '1';
			} elseif ( 'user' === $key ) {
				if ( ! $has_val && ( $i + 1 ) < $count && 0 !== strpos( (string) $tokens[ $i + 1 ], '--' ) ) {
					$val = (string) $tokens[ ++$i ];
				}
				$user = is_string( $val ) ? $val : '';
			} elseif ( 'quiet' === $key ) {
				$quiet = true;
			} elseif ( 'color' === $key ) {
				$color = '1';
			} elseif ( 'debug' === $key ) {
				$debug = is_string( $val ) ? $val : true;
			}
		}

		if ( ! self::is_eligible_command( $pos_args ) ) {
			return null;
		}

		$context = self::deduce_context( $pos_args, $context_flag );
		if ( null === $context ) {
			return null;
		}

		$wp_loc = self::locate_wordpress( $cwd, $path_arg );
		if ( null === $wp_loc ) {
			return null;
		}

		$real_root = realpath( $wp_cli_root );
		$real_php  = '' !== $php_binary ? realpath( $php_binary ) : false;
		$php_id    = false !== $real_php ? $real_php : ( '' !== $php_binary ? $php_binary : PHP_BINARY );

		$effective_url = '' !== $blog ? $blog : $url;

		$config_sig = self::config_signature( $cwd );
		if ( null === $config_sig ) {
			return null;
		}

		return [
			'pos_args'     => $pos_args,
			'raw_argv'     => $raw_argv,
			'cwd'          => $cwd,
			'wp_root'      => $wp_loc['wp_root'],
			'wp_config'    => $wp_loc['wp_config'],
			'wp_cli_root'  => false !== $real_root ? $real_root : $wp_cli_root,
			'php_binary'   => $php_id,
			'context'      => $context,
			'url'          => $effective_url,
			'locale'       => $locale,
			'skip_plugins' => $skip_plugins,
			'skip_themes'  => $skip_themes,
			'assume_https' => $assume_https,
			'allow_root'   => $allow_root,
			'user'         => $user,
			'quiet'        => $quiet,
			'color'        => $color,
			'debug'        => $debug,
			'config_sig'   => $config_sig,
			'env_sig'      => self::env_signature(),
		];
	}

	/**
	 * Writes one framed message to a stream.
	 *
	 * @param resource $stream  Target stream.
	 * @param string   $type    Single-byte frame type.
	 * @param string   $payload Raw payload bytes.
	 * @return bool True if all bytes were written.
	 */
	public static function write_frame( $stream, $type, $payload = '' ) {
		$data   = pack( 'CN', ord( $type[0] ), strlen( $payload ) ) . $payload;
		$total  = strlen( $data );
		$offset = 0;

		while ( $offset < $total ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Caller handles broken pipe cleanly.
			$written = @fwrite( $stream, substr( $data, $offset ) );
			if ( false === $written || 0 === $written ) {
				return false;
			}
			$offset += $written;
		}

		return true;
	}

	/**
	 * Reads one framed message from a stream.
	 *
	 * @param resource $stream Source stream.
	 * @return array{0: string, 1: string}|null Tuple of [type, payload] or null on EOF/error.
	 */
	public static function read_frame( $stream ) {
		$header = self::read_exact( $stream, 5 );
		if ( null === $header ) {
			return null;
		}

		/** @var array{type: int<0, 255>, len: int<0, max>}|false $unpacked */
		$unpacked = unpack( 'Ctype/Nlen', $header );
		if ( false === $unpacked ) {
			return null;
		}

		$type    = chr( $unpacked['type'] );
		$len     = $unpacked['len'];
		$payload = '';

		if ( $len > 0 ) {
			$read = self::read_exact( $stream, $len );
			if ( null === $read ) {
				return null;
			}
			$payload = $read;
		}

		return [ $type, $payload ];
	}

	/**
	 * Reads an exact number of bytes from a stream.
	 *
	 * @param resource    $stream Source stream.
	 * @param int<1, max> $length Number of bytes to read.
	 * @return string|null Bytes read, or null on EOF/error.
	 */
	private static function read_exact( $stream, $length ) {
		$buf     = '';
		$buf_len = 0;
		while ( $buf_len < $length ) {
			$remaining = max( 1, $length - $buf_len );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$chunk = @fread( $stream, $remaining );
			if ( false === $chunk || '' === $chunk ) {
				return null;
			}
			$buf    .= $chunk;
			$buf_len = strlen( $buf );
		}

		return $buf;
	}

	/**
	 * Encodes a binary protocol frame (`1-byte type` + `4-byte big-endian length` + payload).
	 *
	 * @param string $type    Single-byte frame tag.
	 * @param string $payload Raw payload bytes.
	 * @return string Encoded wire bytes.
	 */
	public static function encode_frame( $type, $payload = '' ) {
		return $type . pack( 'N', strlen( $payload ) ) . $payload;
	}

	/**
	 * Checks whether STDIN is safe to run without STDIN forwarding.
	 *
	 * Returns true ONLY when STDIN is absent, `/dev/null`, or a 0-byte regular
	 * file. Interactive TTYs and pipes/sockets always return false so prompts
	 * (`WP_CLI::confirm()`, `get_value_from_arg_or_stdin()`) and slow piped
	 * producers always run cold with direct STDIN access.
	 *
	 * @param string[] $pos_args Optional. Positional CLI arguments (kept for signature compatibility).
	 * @param string[] $raw_argv Optional. Raw CLI arguments (kept for signature compatibility).
	 * @return bool True when safe to run without STDIN forwarding.
	 */
	public static function is_stdin_empty_or_tty( array $pos_args = [], array $raw_argv = [] ) {
		unset( $pos_args, $raw_argv );

		if ( ! defined( 'STDIN' ) || ! is_resource( STDIN ) ) {
			return true;
		}

		// Interactive TTY invocations always fall back cold so prompts and
		// interactive STDIN reads never silently receive empty input.
		if ( function_exists( 'stream_isatty' ) && @stream_isatty( STDIN ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$st_in = @fstat( STDIN );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$st_null = @stat( '/dev/null' );
		if ( is_array( $st_in ) && is_array( $st_null )
			&& $st_in['dev'] === $st_null['dev']
			&& $st_in['ino'] === $st_null['ino']
		) {
			return true;
		}

		// Regular file redirected on STDIN: safe only if 0 bytes.
		if ( is_array( $st_in ) && ( ( $st_in['mode'] & 0170000 ) === 0100000 ) ) {
			return 0 === (int) $st_in['size'];
		}

		// Pipes and sockets always fall back cold.
		return false;
	}

	/**
	 * Attempts to dispatch a CLI invocation to an already-running worker for the
	 * matching WordPress site and runtime profile.
	 *
	 * Returns an integer exit code if handled by the worker, or null if the caller
	 * should fall back to normal cold WP-CLI execution.
	 *
	 * @param string[] $raw_argv    Full `$argv` array.
	 * @param string   $wp_cli_root Path to WP-CLI root directory.
	 * @param string   $php_binary  Path to PHP binary.
	 * @return int|null Exit code if executed by worker, or null to fall back.
	 */
	public static function try_dispatch( array $raw_argv, $wp_cli_root, $php_binary ) {
		$cwd = getcwd();
		if ( false === $cwd ) {
			return null;
		}

		$ctx = self::parse_cli_context( $raw_argv, $cwd, $wp_cli_root, $php_binary );
		if ( null === $ctx ) {
			return null;
		}

		$worker_dir = self::get_worker_dir();
		if ( ! self::verify_secure_worker_dir( $worker_dir ) ) {
			return null;
		}

		$sock_path = self::socket_path( $worker_dir, $ctx );
		if ( ! self::verify_secure_socket( $sock_path ) ) {
			return null;
		}

		if ( ! self::is_stdin_empty_or_tty( $ctx['pos_args'], $raw_argv ) ) {
			return null;
		}

		$errno  = 0;
		$errstr = '';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$sock = @stream_socket_client( 'unix://' . $sock_path, $errno, $errstr, 0.2 );
		if ( ! is_resource( $sock ) ) {
			// Stale socket left by a killed worker; clean it up and fall back.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $sock_path );
			return null;
		}

		// Long-running commands (e.g. search-replace, post generate) may stay silent
		// well past PHP's default 60s socket timeout. Never time out mid-execution.
		stream_set_timeout( $sock, 86400 );

		$is_stdout_tty = defined( 'STDOUT' ) && is_resource( STDOUT ) && function_exists( 'stream_isatty' ) && @stream_isatty( STDOUT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$is_stderr_tty = defined( 'STDERR' ) && is_resource( STDERR ) && function_exists( 'stream_isatty' ) && @stream_isatty( STDERR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$shell_pipe = getenv( 'SHELL_PIPE' );
		$columns    = getenv( 'COLUMNS' );
		$request    = [
			'v'             => self::VERSION,
			'argv'          => $raw_argv,
			'pos_args'      => $ctx['pos_args'],
			'cwd'           => $cwd,
			'is_stdout_tty' => $is_stdout_tty,
			'is_stderr_tty' => $is_stderr_tty,
			'shell_pipe'    => false !== $shell_pipe ? $shell_pipe : null,
			'columns'       => false !== $columns ? $columns : null,
			'user'          => $ctx['user'],
			'quiet'         => $ctx['quiet'],
			'color'         => $ctx['color'],
			'debug'         => $ctx['debug'],
			'mutating_boot' => self::is_mutating_boot_command( $ctx['pos_args'] ),
		];

		$encoded = json_encode( $request );
		if ( false === $encoded || ! self::write_frame( $sock, self::FRAME_REQUEST, $encoded ) ) {
			fclose( $sock );
			return null;
		}

		$accepted  = false;
		$exit_code = null;
		while ( true ) {
			$frame = self::read_frame( $sock );
			if ( null === $frame ) {
				if ( $accepted ) {
					// Request was already accepted for execution; NEVER fall back and risk
					// executing a mutating command twice.
					if ( defined( 'STDERR' ) && is_resource( STDERR ) ) {
						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						@fwrite( STDERR, "Error: Lost connection to WP-CLI worker while executing command.\n" );
					}
					$exit_code = 1;
				}
				break;
			}

			list( $type, $payload ) = $frame;
			if ( self::FRAME_ACCEPTED === $type ) {
				$accepted = true;
				// Acknowledge acceptance so the worker releases the forked child only after
				// we have committed to not falling back to a duplicate cold execution.
				if ( ! self::write_frame( $sock, self::FRAME_ACK ) ) {
					if ( defined( 'STDERR' ) && is_resource( STDERR ) ) {
						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						@fwrite( STDERR, "Error: Lost connection to WP-CLI worker while acknowledging command.\n" );
					}
					$exit_code = 1;
					break;
				}
			} elseif ( self::FRAME_STDOUT === $type ) {
				$accepted = true;
				if ( '' !== $payload && defined( 'STDOUT' ) && is_resource( STDOUT ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$st        = @fstat( STDOUT );
					$mode      = is_array( $st ) && isset( $st['mode'] ) ? ( (int) $st['mode'] & 0170000 ) : 0;
					$is_stream = ( 0010000 === $mode || 0140000 === $mode );

					$total      = strlen( $payload );
					$offset     = 0;
					$write_fail = false;
					while ( $offset < $total ) {
						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						$written = @fwrite( STDOUT, substr( $payload, $offset ) );
						if ( false === $written ) {
							$write_fail = true;
							break;
						}
						if ( 0 === $written ) {
							if ( ! $is_stream ) {
								$write_fail = true;
								break;
							}
							// A nonblocking pipe/socket buffer may be temporarily full; wait for
							// writability before concluding the downstream reader closed.
							$r = null;
							$w = [ STDOUT ];
							$e = null;
							// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
							$ready = @stream_select( $r, $w, $e, 5 );
							if ( false === $ready || 0 === $ready ) {
								$write_fail = true;
								break;
							}
							// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
							$written = @fwrite( STDOUT, substr( $payload, $offset ) );
							if ( false === $written || 0 === $written ) {
								$write_fail = true;
								break;
							}
						}
						$offset += $written;
					}
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					if ( ! $write_fail && false === @fflush( STDOUT ) ) {
						$write_fail = true;
					}
					if ( $write_fail ) {
						// Distinguish a closed downstream pipe/socket (e.g. `| head`, exit 0)
						// from a file write failure such as ENOSPC / RLIMIT_FSIZE (exit 1).
						if ( $is_stream ) {
							$exit_code = 0;
						} else {
							if ( defined( 'STDERR' ) && is_resource( STDERR ) ) {
								// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
								@fwrite( STDERR, "Error: Failed writing command output to STDOUT.\n" );
							}
							$exit_code = 1;
						}
						break;
					}
				}
			} elseif ( self::FRAME_STDERR === $type ) {
				$accepted = true;
				if ( '' !== $payload ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					@fwrite( STDERR, $payload );
					fflush( STDERR );
				}
			} elseif ( self::FRAME_EXIT === $type ) {
				/** @var array{code: int}|false $unpacked */
				$unpacked  = strlen( $payload ) === 4 ? unpack( 'Ncode', $payload ) : false;
				$exit_code = false !== $unpacked ? (int) $unpacked['code'] : 1;
				break;
			} elseif ( self::FRAME_FALLBACK === $type ) {
				if ( $accepted ) {
					$exit_code = 1;
				}
				break;
			}
		}

		fclose( $sock );
		return $exit_code;
	}

	/**
	 * Reads the current invalidation generation token for a site.
	 *
	 * Workers snapshot this token before loading WordPress and re-check it before
	 * publishing their socket so an invalidation occurring during startup prevents
	 * a stale worker from ever accepting requests.
	 *
	 * @param string $worker_dir Worker runtime directory.
	 * @param string $site_hash  Site hash prefix (`site_hash()`).
	 * @return string Generation token (`'0'` if absent).
	 */
	public static function read_site_generation( $worker_dir, $site_hash ) {
		if ( ! self::verify_secure_worker_dir( $worker_dir ) ) {
			return '0';
		}

		$gen_path = $worker_dir . '/' . $site_hash . '.gen';
		if ( is_link( $gen_path ) || ! is_file( $gen_path ) ) {
			return '0';
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$val = @file_get_contents( $gen_path );
		return is_string( $val ) && '' !== $val ? $val : '0';
	}

	/**
	 * Atomically bumps the per-site invalidation generation token.
	 *
	 * @param string $worker_dir Worker runtime directory.
	 * @param string $site_hash  Site hash prefix (`site_hash()`).
	 * @return bool True if the generation token was updated or cleared.
	 */
	public static function bump_site_generation( $worker_dir, $site_hash ) {
		if ( ! self::verify_secure_worker_dir( $worker_dir ) ) {
			return false;
		}

		$gen_path = $worker_dir . '/' . $site_hash . '.gen';
		if ( is_link( $gen_path ) ) {
			return false;
		}

		$pid   = (int) getmypid();
		$token = sprintf( '%.6f:%d:%d', microtime( true ), $pid, mt_rand( 1000, 999999 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
		$tmp   = $gen_path . '.tmp.' . (string) $pid;
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_link( $tmp ) && false !== @file_put_contents( $tmp, $token ) ) {
			@chmod( $tmp, 0600 );
			if ( @rename( $tmp, $gen_path ) ) {
				return true;
			}
			@unlink( $tmp );
		}
		// On write/rename failure (e.g. disk quota), unlinking the marker flips
		// `read_site_generation()` to `'0'`, which still aborts any booting worker
		// whose snapshotted generation token is non-`'0'`.
		if ( is_file( $gen_path ) ) {
			@unlink( $gen_path );
		}
		// phpcs:enable

		return ! file_exists( $gen_path );
	}

	/**
	 * Synchronously invalidates and shuts down running workers for a given site.
	 *
	 * @param string      $worker_dir   Worker runtime directory.
	 * @param string      $site_hash    Site hash prefix (`site_hash()`).
	 * @param string|null $exclude_sock Optional socket path to skip (e.g. caller's own socket).
	 * @param string      $payload      Optional invalidation payload (empty = unconditional;
	 *                                  JSON `{"options":[...]}` = peer boot-dependency check).
	 * @return void
	 */
	public static function invalidate_site_workers( $worker_dir, $site_hash, $exclude_sock = null, $payload = '' ) {
		if ( ! self::verify_secure_worker_dir( $worker_dir ) ) {
			return;
		}

		// Bump the site generation marker first so any worker currently booting
		// WordPress before binding its socket will abort publication.
		self::bump_site_generation( $worker_dir, $site_hash );

		$pattern = $worker_dir . '/' . $site_hash . '-*.sock';
		$socks   = glob( $pattern );
		if ( ! is_array( $socks ) ) {
			return;
		}

		foreach ( $socks as $sock_path ) {
			if ( null !== $exclude_sock && $sock_path === $exclude_sock ) {
				continue;
			}
			if ( ! self::verify_secure_socket( $sock_path ) ) {
				continue;
			}

			$errno  = 0;
			$errstr = '';
			$acked  = false;
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$conn = @stream_socket_client( 'unix://' . $sock_path, $errno, $errstr, 0.2 );
			if ( is_resource( $conn ) ) {
				stream_set_timeout( $conn, 1, 0 );
				if ( self::write_frame( $conn, self::FRAME_INVALIDATE, $payload ) ) {
					// Wait for worker acknowledgment so socket is guaranteed unlinked before we return.
					$ack   = self::read_frame( $conn );
					$acked = is_array( $ack ) && self::FRAME_ACK === $ack[0];
				}
				fclose( $conn );
			}

			if ( ! $acked ) {
				// Worker refused connection or timed out without ACK: unlink its socket
				// immediately and terminate the unresponsive worker so no subsequent
				// command can connect to stale state.
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				@unlink( $sock_path );
				$pid_path = substr( $sock_path, 0, -5 ) . '.pid';
				if ( ! is_link( $pid_path ) && is_file( $pid_path ) && function_exists( 'posix_kill' ) && defined( 'SIGTERM' ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$pid_raw = @file_get_contents( $pid_path );
					if ( is_string( $pid_raw ) && 1 === preg_match( '/^[0-9]+$/', trim( $pid_raw ) ) ) {
						$worker_pid = (int) trim( $pid_raw );
						if ( $worker_pid > 1 && getmypid() !== $worker_pid ) {
							// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
							@posix_kill( $worker_pid, SIGTERM );
						}
					}
				}
			}
		}
	}
}
