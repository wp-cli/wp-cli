<?php

namespace WP_CLI\Bootstrap;

use WP_CLI;

/**
 * Class IncludeFallbackAutoloader.
 *
 * Loads the fallback autoloader that is provided through the `composer.json`
 * file.
 *
 * @package WP_CLI\Bootstrap
 */
final class IncludeFallbackAutoloader extends AutoloaderStep {

	/**
	 * Whether the fallback autoloader step has finished running.
	 *
	 * @var bool
	 */
	private static $loaded = false;

	/**
	 * Cached map of normalized bundled `autoload_files.php` file paths keyed by vendor directory.
	 *
	 * @var array<string, array<string, true>>
	 */
	private static $early_bundled_files_cache = [];

	/**
	 * Process this single bootstrapping step.
	 *
	 * Keeps WP-CLI's framework autoloaders ahead of the Composer fallback
	 * autoloader so older framework copies in vendor directories cannot shadow
	 * the running framework, and marks commands registered by bundled packages
	 * accordingly.
	 *
	 * @param BootstrapState $state Contextual state to pass into the step.
	 *
	 * @return BootstrapState Modified state to pass to the next step.
	 */
	public function process( BootstrapState $state ) {
		$this->state      = $state;
		$autoloader_paths = $this->get_autoloader_paths();

		if ( false === $autoloader_paths ) {
			self::$loaded = true;
			return $state;
		}

		$found_autoloader = false;

		foreach ( $autoloader_paths as $autoloader_path ) {
			if ( ! is_readable( $autoloader_path ) ) {
				continue;
			}

			$found_autoloader = true;

			if ( 0 === strpos( $autoloader_path, 'phar://' ) ) {
				$this->load_phar_autoloader( $autoloader_path );
			} else {
				$this->load_composer_autoloader( $autoloader_path );
			}
		}

		if ( ! $found_autoloader ) {
			$this->handle_failure();
		}

		$this->promote_framework_autoloaders();

		self::$loaded = true;

		return $this->state;
	}

	/**
	 * Whether `IncludeFallbackAutoloader::process()` has already finished running.
	 *
	 * @return bool
	 */
	public static function has_loaded() {
		return self::$loaded;
	}

	/**
	 * Check whether a file registering a command before `IncludeFallbackAutoloader` ran
	 * is a bundled Composer `autoload.files` entry or lives inside the running Phar
	 * (for example, when a `--require` file loaded `vendor/autoload.php` early).
	 *
	 * @param string      $caller_file  Path to the file invoking `WP_CLI::add_command()`.
	 * @param string|null $vendor_dir   Optional. Vendor directory path; defaults to `WP_CLI_VENDOR_DIR`.
	 * @param string|null $running_phar Optional. Running Phar URL; defaults to `Phar::running( true )`.
	 * @return bool
	 */
	public static function is_early_bundled_autoload_caller( $caller_file, $vendor_dir = null, $running_phar = null ) {
		if ( self::$loaded || '' === $caller_file ) {
			return false;
		}

		if ( null === $vendor_dir ) {
			if ( ! defined( 'WP_CLI_VENDOR_DIR' ) ) {
				return false;
			}
			$vendor_dir = WP_CLI_VENDOR_DIR;
		}

		$vendor_dir = rtrim( $vendor_dir, '/\\' );
		if ( '' === $vendor_dir ) {
			return false;
		}

		if ( 0 === strpos( $vendor_dir, 'phar://' ) ) {
			$normalized_caller = \WP_CLI\Path::normalize( $caller_file );
			$normalized_vendor = rtrim( \WP_CLI\Path::normalize( $vendor_dir ), '/' ) . '/';
			$phar_vendor_dirs  = [ $normalized_vendor ];

			if ( null === $running_phar && class_exists( 'Phar', false ) ) {
				$running_phar = \Phar::running( true );
			}
			if ( is_string( $running_phar ) && '' !== $running_phar ) {
				$phar_vendor_dirs[] = rtrim( \WP_CLI\Path::normalize( $running_phar ), '/' ) . '/vendor/';
			}

			foreach ( $phar_vendor_dirs as $phar_vendor_dir ) {
				if ( 0 === strpos( $normalized_caller, $phar_vendor_dir ) ) {
					return true;
				}
			}

			return false;
		}

		if ( ! isset( self::$early_bundled_files_cache[ $vendor_dir ] ) ) {
			$bundled_files  = [];
			$files_map_path = $vendor_dir . '/composer/autoload_files.php';
			if ( is_readable( $files_map_path ) ) {
				$autoload_files = include $files_map_path;
				if ( is_array( $autoload_files ) ) {
					$package_map = self::get_package_bundled_map( $vendor_dir );
					foreach ( $autoload_files as $file_path ) {
						if ( is_string( $file_path ) && self::is_path_bundled( $file_path, $package_map ) ) {
							$resolved                     = realpath( $file_path );
							$normalized                   = str_replace( '\\', '/', false !== $resolved ? $resolved : $file_path );
							$bundled_files[ $normalized ] = true;
						}
					}
				}
			}
			self::$early_bundled_files_cache[ $vendor_dir ] = $bundled_files;
		}

		if ( empty( self::$early_bundled_files_cache[ $vendor_dir ] ) ) {
			return false;
		}

		$resolved   = realpath( $caller_file );
		$normalized = str_replace( '\\', '/', false !== $resolved ? $resolved : $caller_file );

		return isset( self::$early_bundled_files_cache[ $vendor_dir ][ $normalized ] );
	}

	/**
	 * Safely read `WP_CLI::is_registering_bundled()` when running against mixed framework versions.
	 *
	 * @return bool
	 */
	private static function is_registering_bundled() {
		return is_callable( [ WP_CLI::class, 'is_registering_bundled' ] )
			&& WP_CLI::is_registering_bundled();
	}

	/**
	 * Safely update `WP_CLI::set_registering_bundled()` when running against mixed framework versions.
	 *
	 * @param bool $is_bundled Whether subsequent registrations are bundled.
	 * @return void
	 */
	private static function set_registering_bundled( $is_bundled ) {
		if ( is_callable( [ WP_CLI::class, 'set_registering_bundled' ] ) ) {
			WP_CLI::set_registering_bundled( $is_bundled );
		}
	}

	/**
	 * Load a Phar fallback autoloader, marking all registered commands as bundled.
	 *
	 * @param string $autoloader_path Path to the Phar autoloader file.
	 * @return void
	 */
	private function load_phar_autoloader( $autoloader_path ) {
		$previous_bundled = self::is_registering_bundled();
		self::set_registering_bundled( true );

		try {
			WP_CLI::debug(
				sprintf(
					'Loading detected autoloader: %s',
					$autoloader_path
				),
				'bootstrap'
			);
			require $autoloader_path;
		} catch ( \Exception $exception ) {
			WP_CLI::warning(
				"Failed to load autoloader '{$autoloader_path}'. Reason: "
				. $exception->getMessage()
			);
		} finally {
			self::set_registering_bundled( $previous_bundled );
		}
	}

	/**
	 * Load a Composer fallback autoloader, marking commands registered from
	 * bundled packages' `autoload.files` entries as bundled.
	 *
	 * @param string $autoloader_path Path to the Composer `autoload.php` file.
	 * @return void
	 */
	private function load_composer_autoloader( $autoloader_path ) {
		$vendor_dir     = dirname( $autoloader_path );
		$files_map_path = $vendor_dir . '/composer/autoload_files.php';
		$deferred_files = [];

		if ( is_readable( $files_map_path ) ) {
			try {
				$autoload_files = require $files_map_path;
			} catch ( \Exception $exception ) {
				WP_CLI::warning(
					"Failed to load autoload files map '{$files_map_path}'. Reason: "
					. $exception->getMessage()
				);
				$autoload_files = [];
			}

			if ( is_array( $autoload_files ) ) {
				if ( ! isset( $GLOBALS['__composer_autoload_files'] ) || ! is_array( $GLOBALS['__composer_autoload_files'] ) ) {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Composer's file-load registry.
					$GLOBALS['__composer_autoload_files'] = [];
				}

				foreach ( $autoload_files as $file_id => $file_path ) {
					if ( is_string( $file_id ) && is_string( $file_path ) && empty( $GLOBALS['__composer_autoload_files'][ $file_id ] ) ) {
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Composer's file-load registry.
						$GLOBALS['__composer_autoload_files'][ $file_id ] = true;
						$deferred_files[ $file_id ]                       = $file_path;
					}
				}
			}
		}

		$load_failed = false;

		try {
			WP_CLI::debug(
				sprintf(
					'Loading detected autoloader: %s',
					$autoloader_path
				),
				'bootstrap'
			);
			require $autoloader_path;
		} catch ( \Exception $exception ) {
			$load_failed = true;
			WP_CLI::warning(
				"Failed to load autoloader '{$autoloader_path}'. Reason: "
				. $exception->getMessage()
			);
		} finally {
			if ( isset( $GLOBALS['__composer_autoload_files'] ) && is_array( $GLOBALS['__composer_autoload_files'] ) ) {
				foreach ( array_keys( $deferred_files ) as $file_id ) {
					unset( $GLOBALS['__composer_autoload_files'][ $file_id ] );
				}
			}
		}

		$this->promote_framework_autoloaders();

		if ( $load_failed || empty( $deferred_files ) ) {
			return;
		}

		$bundled_file_flags = self::get_cached_bundled_file_flags( $vendor_dir, $deferred_files );
		$require_file       = \Closure::bind(
			static function ( $file ) {
				require $file;
			},
			null,
			null
		);

		foreach ( $deferred_files as $file_id => $file_path ) {
			if ( ! isset( $GLOBALS['__composer_autoload_files'] ) || ! is_array( $GLOBALS['__composer_autoload_files'] ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Composer's file-load registry.
				$GLOBALS['__composer_autoload_files'] = [];
			}
			if ( ! empty( $GLOBALS['__composer_autoload_files'][ $file_id ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Composer's file-load registry.
			$GLOBALS['__composer_autoload_files'][ $file_id ] = true;

			if ( null === $require_file ) {
				continue;
			}

			$is_bundled       = ! empty( $bundled_file_flags[ $file_id ] );
			$previous_bundled = self::is_registering_bundled();
			self::set_registering_bundled( $is_bundled );

			try {
				$require_file( $file_path );
			} catch ( \Exception $exception ) {
				WP_CLI::warning(
					"Failed to load autoload file '{$file_path}'. Reason: "
					. $exception->getMessage()
				);
				break;
			} finally {
				self::set_registering_bundled( $previous_bundled );
			}
		}
	}

	/**
	 * Resolve bundled status for each Composer autoload file, caching the result
	 * on disk as non-executable JSON keyed by vendor directory, Composer metadata
	 * timestamps, and the exact deferred file set.
	 *
	 * @param string                $vendor_dir     Path to the Composer vendor directory.
	 * @param array<string, string> $deferred_files Map of Composer file IDs to paths.
	 * @return array<string, bool> Map of Composer file IDs to bundled status.
	 */
	private static function get_cached_bundled_file_flags( $vendor_dir, array $deferred_files ) {
		$cache_dir = \WP_CLI\Utils\get_cache_dir();
		$cache_ok  = '' !== $cache_dir && '/dev/null' !== $cache_dir && 0 !== strpos( $cache_dir, '/dev/null/' );

		$cache_file = '';
		if ( $cache_ok ) {
			$real_vendor    = realpath( $vendor_dir ) ?: $vendor_dir;
			$installed_json = $real_vendor . '/composer/installed.json';
			$files_php      = $real_vendor . '/composer/autoload_files.php';
			$root_composer  = self::get_root_dir( $real_vendor ) . '/composer.json';
			$real_root      = realpath( $root_composer ) ?: $root_composer;

			$deferred_sig_parts = [];
			foreach ( $deferred_files as $file_id => $file_path ) {
				$deferred_sig_parts[] = $file_id . '=' . $file_path;
			}
			sort( $deferred_sig_parts, SORT_STRING );

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Non-existent files safely return false.
			$sig        = $real_vendor
				. '|' . $real_root
				. '|' . (string) @filemtime( $installed_json )
				. '|' . (string) @filemtime( $files_php )
				. '|' . (string) @filemtime( $real_root )
				. '|' . hash( 'sha256', implode( "\0", $deferred_sig_parts ) );
			$cache_file = rtrim( $cache_dir, '/\\' ) . '/autoload-bundled-' . hash( 'sha256', $sig ) . '.json';

			if ( ! is_link( $cache_file ) && is_file( $cache_file ) && is_readable( $cache_file ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cache read.
				$raw    = @file_get_contents( $cache_file );
				$cached = is_string( $raw ) ? json_decode( $raw, true ) : null;
				if ( is_array( $cached ) && count( $cached ) === count( $deferred_files ) ) {
					/** @var array<string, bool> $typed_flags */
					$typed_flags = [];
					$valid       = true;
					foreach ( array_keys( $deferred_files ) as $file_id ) {
						if ( ! array_key_exists( $file_id, $cached ) || ! is_bool( $cached[ $file_id ] ) ) {
							$valid = false;
							break;
						}
						$typed_flags[ $file_id ] = $cached[ $file_id ];
					}
					if ( $valid ) {
						return $typed_flags;
					}
				}
			}
		}

		$package_map = self::get_package_bundled_map( $vendor_dir );
		$flags       = [];
		foreach ( $deferred_files as $file_id => $file_path ) {
			$flags[ $file_id ] = self::is_path_bundled( $file_path, $package_map );
		}

		if ( '' !== $cache_file ) {
			$dir     = dirname( $cache_file );
			$encoded = json_encode( $flags );
			// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cache write.
			if ( is_string( $encoded ) && ( is_dir( $dir ) || @mkdir( $dir, 0755, true ) ) && is_writable( $dir ) ) {
				try {
					$suffix = bin2hex( random_bytes( 8 ) );
				} catch ( \Exception $e ) {
					$suffix = (string) mt_rand( 100000, 999999 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
				}
				$tmp = $cache_file . '.tmp.' . (string) (int) getmypid() . '.' . $suffix;
				// Open exclusively (`x` mode) so a pre-planted symlink or colliding file is never followed.
				$fp = @fopen( $tmp, 'xb' );
				if ( false !== $fp ) {
					$written = @fwrite( $fp, $encoded );
					@fclose( $fp );
					if ( strlen( $encoded ) !== $written || ! @rename( $tmp, $cache_file ) ) {
						@unlink( $tmp );
					}
				}
			}
			// phpcs:enable
		}

		return $flags;
	}

	/**
	 * Keep WP-CLI's framework autoloaders ahead of the Composer fallback autoloader.
	 *
	 * @return void
	 */
	private function promote_framework_autoloaders() {
		$current_autoloaders   = spl_autoload_functions() ?: [];
		$framework_autoloaders = [];

		foreach ( $current_autoloaders as $autoloader ) {
			if ( is_array( $autoloader ) && $autoloader[0] instanceof \WP_CLI\Autoloader ) {
				$framework_autoloaders[] = $autoloader[0];
			}
		}

		foreach ( array_reverse( $framework_autoloaders ) as $framework_autoloader ) {
			$framework_autoloader->unregister();
			$framework_autoloader->register( true );
		}
	}

	/**
	 * Build a longest-prefix-first map of normalized package directories to their bundled status.
	 *
	 * A package is considered bundled if it declares `"extra": { "bundled": true }`,
	 * is `wp-cli/wp-cli`, or is required directly by `wp-cli/wp-cli-bundle`.
	 * The vendor directory itself is mapped to `false` so dependencies inside `vendor/`
	 * never inherit bundled status from a bundled root package.
	 *
	 * @param string $vendor_dir Path to the Composer vendor directory.
	 * @return array<string, bool> Map of normalized directory paths (with trailing slash) to bundled status, longest first.
	 */
	public static function get_package_bundled_map( $vendor_dir ) {
		$vendor_dir = rtrim( $vendor_dir, '/\\' );
		$map        = [];
		$packages   = self::read_installed_packages( $vendor_dir . '/composer/installed.json' );

		$bundle_requires = [];

		// Check root package composer.json (e.g. when running inside a wp-cli-bundle or bundled command checkout).
		$root_dir     = self::get_root_dir( $vendor_dir );
		$root_package = self::read_json( $root_dir . '/composer.json' );
		if ( ! empty( $root_package ) ) {
			$root_name = isset( $root_package['name'] ) && is_string( $root_package['name'] ) ? $root_package['name'] : '';
			if ( 'wp-cli/wp-cli-bundle' === $root_name && isset( $root_package['require'] ) && is_array( $root_package['require'] ) ) {
				$bundle_requires = array_merge( $bundle_requires, array_keys( $root_package['require'] ) );
			}
			if ( 'wp-cli/wp-cli' === $root_name || self::has_bundled_extra( $root_package ) ) {
				$map[ self::normalize_directory( $root_dir ) ] = true;
			}
		}

		// Exclude the vendor subtree from inheriting a bundled root package's status.
		$map[ self::normalize_directory( $vendor_dir ) ] = false;

		// Collect packages required by wp-cli/wp-cli-bundle if installed as a dependency.
		foreach ( $packages as $package ) {
			$name = isset( $package['name'] ) && is_string( $package['name'] ) ? $package['name'] : '';
			if ( 'wp-cli/wp-cli-bundle' === $name && isset( $package['require'] ) && is_array( $package['require'] ) ) {
				$bundle_requires = array_merge( $bundle_requires, array_keys( $package['require'] ) );
			}
		}

		$bundle_require_map = array_fill_keys( $bundle_requires, true );

		foreach ( $packages as $package ) {
			$name = isset( $package['name'] ) && is_string( $package['name'] ) ? $package['name'] : '';
			if ( '' === $name ) {
				continue;
			}

			$is_bundled = 'wp-cli/wp-cli' === $name
				|| self::has_bundled_extra( $package )
				|| ( isset( $bundle_require_map[ $name ] ) && 0 === strpos( $name, 'wp-cli/' ) );

			if ( isset( $package['install-path'] ) && is_string( $package['install-path'] ) && '' !== $package['install-path'] ) {
				$install_path = $vendor_dir . '/composer/' . $package['install-path'];
			} else {
				$install_path = $vendor_dir . '/' . $name;
			}

			$map[ self::normalize_directory( $install_path ) ] = $is_bundled;
		}

		uksort(
			$map,
			static function ( $a, $b ) {
				return strlen( $b ) <=> strlen( $a );
			}
		);

		return $map;
	}

	/**
	 * Check whether a file path belongs to a bundled package using a longest-prefix package map.
	 *
	 * @param string              $file_path   Path to check.
	 * @param array<string, bool> $package_map Normalized directory map from `get_package_bundled_map()`.
	 * @return bool
	 */
	public static function is_path_bundled( $file_path, array $package_map ) {
		if ( '' === $file_path || empty( $package_map ) ) {
			return false;
		}

		$resolved   = realpath( $file_path );
		$normalized = str_replace( '\\', '/', false !== $resolved ? $resolved : $file_path );

		foreach ( $package_map as $dir => $is_bundled ) {
			if ( 0 === strpos( $normalized, $dir ) ) {
				return $is_bundled;
			}
		}

		return false;
	}

	/**
	 * Check whether a Composer package definition declares `"extra": { "bundled": true }`.
	 *
	 * @param array<mixed> $package Decoded package metadata.
	 * @return bool
	 */
	private static function has_bundled_extra( array $package ) {
		return isset( $package['extra'] )
			&& is_array( $package['extra'] )
			&& ! empty( $package['extra']['bundled'] )
			&& true === $package['extra']['bundled'];
	}

	/**
	 * Normalize a directory path with forward slashes and a trailing slash.
	 *
	 * @param string $path Directory path.
	 * @return string
	 */
	private static function normalize_directory( $path ) {
		$resolved   = realpath( $path );
		$normalized = str_replace( '\\', '/', false !== $resolved ? $resolved : $path );

		return rtrim( $normalized, '/' ) . '/';
	}

	/**
	 * Locate the root package directory owning a Composer vendor directory.
	 *
	 * @param string $vendor_dir Path to the Composer vendor directory.
	 * @return string
	 */
	private static function get_root_dir( $vendor_dir ) {
		$installed_php = $vendor_dir . '/composer/installed.php';
		if ( is_file( $installed_php ) && is_readable( $installed_php ) ) {
			$data = include $installed_php;
			if ( is_array( $data )
				&& isset( $data['root'] )
				&& is_array( $data['root'] )
				&& isset( $data['root']['install_path'] )
				&& is_string( $data['root']['install_path'] )
			) {
				$root_dir = rtrim( $data['root']['install_path'], '/\\' );
				if ( '' !== $root_dir && is_dir( $root_dir ) ) {
					return $root_dir;
				}
			}
		}

		return dirname( $vendor_dir );
	}

	/**
	 * Read package definitions out of Composer's `installed.json`.
	 *
	 * @param string $path Path to `installed.json`.
	 * @return array<array<mixed>>
	 */
	private static function read_installed_packages( $path ) {
		$data = self::read_json( $path );
		if ( empty( $data ) ) {
			return [];
		}

		$list = isset( $data['packages'] ) && is_array( $data['packages'] ) ? $data['packages'] : $data;

		$packages = [];
		foreach ( $list as $package ) {
			if ( is_array( $package ) ) {
				$packages[] = $package;
			}
		}

		return $packages;
	}

	/**
	 * Read and decode a JSON file.
	 *
	 * @param string $path Path to JSON file.
	 * @return array<mixed>
	 */
	private static function read_json( $path ) {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return [];
		}

		$contents = file_get_contents( $path );
		if ( false === $contents ) {
			return [];
		}

		$data = json_decode( $contents, true );

		return is_array( $data ) ? $data : [];
	}

	/**
	 * Get the autoloader paths to scan for an autoloader.
	 *
	 * @return string[] Array of autoloader paths, or an empty array if none are found.
	 */
	protected function get_autoloader_paths() {
		$autoloader_paths = [
			WP_CLI_VENDOR_DIR . '/autoload.php',
		];

		$custom_vendor = $this->get_custom_vendor_folder();
		if ( false !== $custom_vendor ) {
			array_unshift(
				$autoloader_paths,
				WP_CLI_ROOT . '/../../../' . $custom_vendor . '/autoload.php'
			);
		}

		WP_CLI::debug(
			sprintf(
				'Fallback autoloader paths: %s',
				implode( ', ', $autoloader_paths )
			),
			'bootstrap'
		);

		return $autoloader_paths;
	}
}
