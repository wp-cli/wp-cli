<?php

namespace WP_CLI\Bootstrap;

use WP_CLI;
use WP_CLI\OpcacheRestarter;
use WP_CLI\Utils;

/**
 * Class RestartWithOpcache.
 *
 * Restarts PHP with OPcache's file cache enabled when `WP_CLI_OPCACHE` is set,
 * as an environment variable or in the `env` section of a config file, so
 * compiled code is reused between runs.
 *
 * This runs before any `--require` files or packages are loaded, so that they
 * only run in the restarted process.
 *
 * @package WP_CLI\Bootstrap
 */
final class RestartWithOpcache implements BootstrapStep {

	/**
	 * Process this single bootstrapping step.
	 *
	 * @param BootstrapState $state Contextual state to pass into the step.
	 *
	 * @return BootstrapState Modified state to pass to the next step.
	 */
	public function process( BootstrapState $state ) {
		if ( OpcacheRestarter::handle_restarted() ) {
			if ( OpcacheRestarter::is_file_cache_active() ) {
				WP_CLI::debug( 'Using OPcache\'s file cache in ' . ini_get( 'opcache.file_cache' ), 'bootstrap' );
			}
			return $state;
		}

		// `false`, `off`, `no` and `0` turn it off, as do an empty or unset value.
		$enabled = filter_var( Utils\get_env_or_config( 'WP_CLI_OPCACHE' ), FILTER_VALIDATE_BOOLEAN );
		if ( ! $enabled || ! extension_loaded( 'Zend OPcache' ) ) {
			return $state;
		}

		// `opcache.enable` is on by default, so this was turned off on purpose. OPcache
		// wouldn't cache anything in the restarted process either.
		if ( ! ini_get( 'opcache.enable' ) ) {
			WP_CLI::debug( 'Not restarting with OPcache: opcache.enable is off.', 'bootstrap' );
			return $state;
		}

		$cache_dir = Utils\get_cache_dir() . '/opcache';

		// The path is written into an ini file as a double-quoted value.
		if ( false !== strpbrk( $cache_dir, "\"\r\n" ) ) {
			WP_CLI::debug( "Not restarting with OPcache: {$cache_dir} contains a quote or line break.", 'bootstrap' );
			return $state;
		}
		if ( ! is_dir( $cache_dir ) && ! @mkdir( $cache_dir, 0700, true ) && ! is_dir( $cache_dir ) ) {
			WP_CLI::debug( "Not restarting with OPcache: cannot create {$cache_dir}.", 'bootstrap' );
			return $state;
		}

		if ( ! is_writable( $cache_dir ) ) {
			WP_CLI::debug( "Not restarting with OPcache: {$cache_dir} is not writable.", 'bootstrap' );
			return $state;
		}

		// OPcache runs the compiled code it finds in the file cache. A directory that other
		// users can write to, e.g. one created in advance in a shared WP_CLI_CACHE_DIR, would
		// let them inject code. It's created with 0700 above, so this only rejects existing ones.
		if ( ! Utils\is_windows() && ! self::is_private_dir( $cache_dir ) ) {
			WP_CLI::debug( "Not restarting with OPcache: {$cache_dir} is writable by other users or owned by another user.", 'bootstrap' );
			return $state;
		}

		if ( OpcacheRestarter::is_file_cache_active() ) {
			WP_CLI::debug( 'Using OPcache\'s file cache in ' . ini_get( 'opcache.file_cache' ), 'bootstrap' );
			return $state;
		}

		// A debugging session would be interrupted by the restart.
		if ( OpcacheRestarter::is_xdebug_active() ) {
			WP_CLI::debug( 'Not restarting with OPcache: Xdebug is active.', 'bootstrap' );
			return $state;
		}

		if ( ! Utils\check_proc_available( null, true ) ) {
			WP_CLI::debug( 'Not restarting with OPcache: proc_open() is disabled.', 'bootstrap' );
			return $state;
		}

		// Exits with the restarted process's exit code, unless PHP can't be restarted.
		( new OpcacheRestarter( $cache_dir ) )->restart();

		return $state;
	}

	/**
	 * Whether a directory is owned by the current user and not writable by the group or others.
	 *
	 * @param string $dir Directory to check.
	 * @return bool
	 */
	private static function is_private_dir( $dir ) {
		clearstatcache( true, $dir );

		// fileperms() and fileowner() follow symlinks, so reject them outright.
		if ( is_link( $dir ) ) {
			return false;
		}

		$perms = @fileperms( $dir );
		if ( false === $perms || ( $perms & 0022 ) ) {
			return false;
		}

		if ( function_exists( 'posix_geteuid' ) && @fileowner( $dir ) !== posix_geteuid() ) {
			return false;
		}

		return true;
	}
}
