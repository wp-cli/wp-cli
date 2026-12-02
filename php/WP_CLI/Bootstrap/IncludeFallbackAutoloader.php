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
	 * Process this single bootstrapping step.
	 *
	 * Keeps WP-CLI's framework autoloaders ahead of the Composer fallback
	 * autoloader so older framework copies in vendor directories cannot shadow
	 * the running framework.
	 *
	 * @param BootstrapState $state Contextual state to pass into the step.
	 *
	 * @return BootstrapState Modified state to pass to the next step.
	 */
	public function process( BootstrapState $state ) {
		$state = parent::process( $state );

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

		return $state;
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
