<?php

namespace WP_CLI\Bootstrap;

use WP_CLI;

/**
 * Class IncludePackageAutoloader.
 *
 * Loads the package autoloader that includes all the external packages.
 *
 * @package WP_CLI\Bootstrap
 */
final class IncludePackageAutoloader extends AutoloaderStep {

	/**
	 * Whether loading the package autoloader failed in the parent step.
	 *
	 * @var bool
	 */
	private $load_failed = false;

	/**
	 * Process this single bootstrapping step.
	 *
	 * Restores pre-existing WP-CLI autoloaders ahead of the package autoloader
	 * before package `autoload.files` execute, so stale dependencies bundled
	 * inside installed packages cannot shadow WP-CLI framework or bundled
	 * command classes either during bootstrap or at runtime.
	 *
	 * @param BootstrapState $state Contextual state to pass into the step.
	 *
	 * @return BootstrapState Modified state to pass to the next step.
	 */
	public function process( BootstrapState $state ) {
		$this->state      = $state;
		$autoloader_paths = $this->get_autoloader_paths();

		if ( false === $autoloader_paths ) {
			return $state;
		}

		$deferred_files = [];
		foreach ( $autoloader_paths as $autoloader_path ) {
			$files_map_path = dirname( $autoloader_path ) . '/composer/autoload_files.php';
			if ( ! is_readable( $files_map_path ) ) {
				continue;
			}

			try {
				$package_files = require $files_map_path;
			} catch ( \Exception $exception ) {
				WP_CLI::warning(
					"Failed to load package autoload files map '{$files_map_path}'. Reason: "
					. $exception->getMessage()
				);
				continue;
			}
			if ( ! is_array( $package_files ) ) {
				continue;
			}

			if ( ! isset( $GLOBALS['__composer_autoload_files'] ) || ! is_array( $GLOBALS['__composer_autoload_files'] ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Composer's file-load registry.
				$GLOBALS['__composer_autoload_files'] = [];
			}

			foreach ( $package_files as $file_id => $file_path ) {
				if ( is_string( $file_id ) && is_string( $file_path ) && empty( $GLOBALS['__composer_autoload_files'][ $file_id ] ) ) {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Composer's file-load registry.
					$GLOBALS['__composer_autoload_files'][ $file_id ] = true;
					$deferred_files[ $file_id ]                       = $file_path;
				}
			}
		}

		$this->load_failed    = false;
		$existing_autoloaders = spl_autoload_functions() ?: [];

		try {
			$state = parent::process( $state );
		} finally {
			if ( isset( $GLOBALS['__composer_autoload_files'] ) && is_array( $GLOBALS['__composer_autoload_files'] ) ) {
				foreach ( array_keys( $deferred_files ) as $file_id ) {
					unset( $GLOBALS['__composer_autoload_files'][ $file_id ] );
				}
			}

			$current_autoloaders = spl_autoload_functions() ?: [];
			foreach ( array_reverse( $existing_autoloaders ) as $autoloader ) {
				if ( ! in_array( $autoloader, $current_autoloaders, true ) ) {
					continue;
				}
				spl_autoload_unregister( $autoloader );
				spl_autoload_register( $autoloader, true, true );
			}
		}

		if ( ! $this->did_load_fail() && ! empty( $deferred_files ) ) {
			$require_file = \Closure::bind(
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
				if ( null !== $require_file ) {
					try {
						$require_file( $file_path );
					} catch ( \Exception $exception ) {
						WP_CLI::warning(
							"Failed to load package autoload file '{$file_path}'. Reason: "
							. $exception->getMessage()
						);
					}
				}
			}
		}

		return $state;
	}

	/**
	 * Get the autoloader paths to scan for an autoloader.
	 *
	 * @return string[]|false Array of strings with autoloader paths, or false
	 *                        to skip.
	 */
	protected function get_autoloader_paths() {
		if ( $this->state->getValue( BootstrapState::IS_PROTECTED_COMMAND, false ) ) {
			return false;
		}

		$runner        = new RunnerInstance();
		$skip_packages = $runner()->config['skip-packages'];
		if ( true === $skip_packages ) {
			WP_CLI::debug( 'Skipped loading packages.', 'bootstrap' );

			return false;
		}

		$autoloader_path = $runner()->get_packages_dir_path() . 'vendor/autoload.php';

		if ( is_readable( $autoloader_path ) ) {
			WP_CLI::debug(
				'Loading packages from: ' . $autoloader_path,
				'bootstrap'
			);

			return [
				$autoloader_path,
			];
		}

		return false;
	}

	/**
	 * Check whether the parent step reported a failure loading the autoloader.
	 *
	 * @return bool
	 */
	private function did_load_fail() {
		return $this->load_failed;
	}

	/**
	 * Handle the failure to find an autoloader.
	 *
	 * @return void
	 */
	protected function handle_failure() {
		$this->load_failed = true;
		WP_CLI::debug( 'No package autoload found to load.', 'bootstrap' );
	}
}
