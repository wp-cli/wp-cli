<?php

use Composer\Autoload\ClassLoader;
use WP_CLI\Dispatcher\CompositeCommand;
use WP_CLI\Dispatcher\LazyCommand;
use WP_CLI\DocParser;
use WP_CLI\ExitException;
use WP_CLI\Tests\TestCase;

class LazyCommandTest extends TestCase {

	/**
	 * @var bool|mixed
	 */
	private $prev_capture_exit;

	/**
	 * @var \WP_CLI\Loggers\Base
	 */
	private $prev_logger;

	/**
	 * @var \WP_CLI\Loggers\Execution
	 */
	private $logger;

	/**
	 * @var array<string, mixed>
	 */
	private $prev_runner_config = [];

	public function set_up(): void {
		parent::set_up();

		$capture_exit = new \ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$capture_exit->setAccessible( true );
		}
		$this->prev_capture_exit = $capture_exit->getValue();
		$capture_exit->setValue( null, true );

		$runner        = WP_CLI::get_runner();
		$runner_config = new \ReflectionProperty( $runner, 'config' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$runner_config->setAccessible( true );
		}
		/** @var array<string, mixed> $current_config */
		$current_config           = (array) $runner_config->getValue( $runner );
		$this->prev_runner_config = $current_config;
		if ( ! array_key_exists( 'debug', $current_config ) ) {
			$current_config['debug'] = false;
			$runner_config->setValue( $runner, $current_config );
		}

		$this->prev_logger = WP_CLI::get_logger();
		$this->logger      = new WP_CLI\Loggers\Execution();
		WP_CLI::set_logger( $this->logger );
	}

	public function tear_down(): void {
		$capture_exit = new \ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$capture_exit->setAccessible( true );
		}
		$capture_exit->setValue( null, $this->prev_capture_exit );

		$runner        = WP_CLI::get_runner();
		$runner_config = new \ReflectionProperty( $runner, 'config' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$runner_config->setAccessible( true );
		}
		$runner_config->setValue( $runner, $this->prev_runner_config );

		WP_CLI::set_logger( $this->prev_logger );

		parent::tear_down();
	}

	public function test_missing_class_error_names_the_full_command(): void {
		$parent = new CompositeCommand( WP_CLI::get_root_command(), 'lazy-parent', new DocParser( '' ) );
		// @phpstan-ignore argument.type
		$command = new LazyCommand( $parent, 'child', 'WP_CLI_Missing_Lazy_Command_Class' );

		$this->expectException( ExitException::class );

		try {
			$command->materialize();
		} finally {
			$this->assertStringContainsString(
				'Callable "WP_CLI_Missing_Lazy_Command_Class" does not exist, and cannot be registered as `wp lazy-parent child`.',
				$this->logger->stderr
			);
		}
	}

	public function test_materialize_loads_parent_class_from_pinned_class_loader(): void {
		$suffix  = bin2hex( random_bytes( 4 ) );
		$base    = 'WP_CLI_Lazy_Base_' . $suffix;
		$derived = 'WP_CLI_Lazy_Derived_' . $suffix;
		$tmp_dir = sys_get_temp_dir() . '/wp-cli-lazy-parent-' . $suffix;
		mkdir( $tmp_dir . '/pinned', 0777, true );
		mkdir( $tmp_dir . '/competing', 0777, true );

		file_put_contents(
			$tmp_dir . "/pinned/{$base}.php",
			"<?php\nabstract class {$base} extends WP_CLI_Command {\n\tconst EXPECTED = 'pinned';\n}\n"
		);
		file_put_contents(
			$tmp_dir . "/pinned/{$derived}.php",
			"<?php\nclass {$derived} extends {$base} {\n\tpublic function check() {}\n}\n"
		);
		file_put_contents(
			$tmp_dir . "/competing/{$base}.php",
			"<?php\nabstract class {$base} extends WP_CLI_Command {}\n"
		);
		file_put_contents(
			$tmp_dir . "/competing/{$derived}.php",
			"<?php\nclass {$derived} extends {$base} {\n\tpublic function check() {}\n}\n"
		);

		$pinned_loader = new ClassLoader( $tmp_dir . '/pinned' );
		$pinned_loader->addClassMap(
			[
				$base    => $tmp_dir . "/pinned/{$base}.php",
				$derived => $tmp_dir . "/pinned/{$derived}.php",
			]
		);
		$pinned_loader->register( true );

		$competing_loader = new ClassLoader( $tmp_dir . '/competing' );
		$competing_loader->addClassMap(
			[
				$base    => $tmp_dir . "/competing/{$base}.php",
				$derived => $tmp_dir . "/competing/{$derived}.php",
			]
		);
		$competing_loader->register( true );

		$before_autoloaders = spl_autoload_functions();
		$before_registered  = ClassLoader::getRegisteredLoaders();

		try {
			$parent = new CompositeCommand( WP_CLI::get_root_command(), 'lazy-parent', new DocParser( '' ) );
			// @phpstan-ignore argument.type
			$command = new LazyCommand( $parent, 'derived', $derived, $pinned_loader );
			$command->materialize();

			$this->assertTrue(
				defined( "{$derived}::EXPECTED" ),
				'Parent class should be loaded from the pinned ClassLoader, not a later-prepended loader.'
			);
			$this->assertSame( 'pinned', constant( "{$derived}::EXPECTED" ) );
			$this->assertSame( $before_autoloaders, spl_autoload_functions() );
			$this->assertSame( array_keys( $before_registered ), array_keys( ClassLoader::getRegisteredLoaders() ) );
		} finally {
			$competing_loader->unregister();
			$pinned_loader->unregister();

			foreach ( [
				$tmp_dir . "/pinned/{$base}.php",
				$tmp_dir . "/pinned/{$derived}.php",
				$tmp_dir . "/competing/{$base}.php",
				$tmp_dir . "/competing/{$derived}.php",
			] as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			foreach ( [ $tmp_dir . '/pinned', $tmp_dir . '/competing', $tmp_dir ] as $dir ) {
				if ( is_dir( $dir ) ) {
					rmdir( $dir );
				}
			}
		}
	}

	public function test_materialize_does_not_promote_unshadowed_loader_for_bundled_parent(): void {
		$suffix  = bin2hex( random_bytes( 4 ) );
		$base    = 'WP_CLI_Bundled_Base_' . $suffix;
		$derived = 'WP_CLI_Community_Child_' . $suffix;
		$tmp_dir = sys_get_temp_dir() . '/wp-cli-lazy-unshadowed-' . $suffix;
		mkdir( $tmp_dir . '/bundle', 0777, true );
		mkdir( $tmp_dir . '/package', 0777, true );

		file_put_contents(
			$tmp_dir . "/bundle/{$base}.php",
			"<?php\nabstract class {$base} extends WP_CLI_Command {\n\tconst SOURCE = 'bundle';\n}\n"
		);
		file_put_contents(
			$tmp_dir . "/package/{$base}.php",
			"<?php\nabstract class {$base} extends WP_CLI_Command {\n\tconst SOURCE = 'stale-package';\n}\n"
		);
		file_put_contents(
			$tmp_dir . "/package/{$derived}.php",
			"<?php\nclass {$derived} extends {$base} {\n\tpublic function check() {}\n}\n"
		);

		$package_loader = new ClassLoader();
		$package_loader->addClassMap(
			[
				$base    => $tmp_dir . "/package/{$base}.php",
				$derived => $tmp_dir . "/package/{$derived}.php",
			]
		);
		$package_loader->register( true );

		// Bundle loader sits ahead of package loader and only knows about the bundled parent.
		$bundle_loader = new ClassLoader();
		$bundle_loader->addClassMap(
			[
				$base => $tmp_dir . "/bundle/{$base}.php",
			]
		);
		$bundle_loader->register( true );

		$before_autoloaders = spl_autoload_functions();

		try {
			$parent = new CompositeCommand( WP_CLI::get_root_command(), 'lazy-parent', new DocParser( '' ) );
			// @phpstan-ignore argument.type
			$command = new LazyCommand( $parent, 'community', $derived, $package_loader );
			$command->materialize();

			$this->assertSame(
				'bundle',
				constant( "{$derived}::SOURCE" ),
				'Unshadowed package loader should not be promoted ahead of the bundle loader for bundled parent classes.'
			);
			$this->assertSame( $before_autoloaders, spl_autoload_functions() );
		} finally {
			$bundle_loader->unregister();
			$package_loader->unregister();

			foreach ( [
				$tmp_dir . "/bundle/{$base}.php",
				$tmp_dir . "/package/{$base}.php",
				$tmp_dir . "/package/{$derived}.php",
			] as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			foreach ( [ $tmp_dir . '/bundle', $tmp_dir . '/package', $tmp_dir ] as $dir ) {
				if ( is_dir( $dir ) ) {
					rmdir( $dir );
				}
			}
		}
	}

	public function test_materialize_ignores_unrelated_opaque_autoloader_ahead_of_pinned_loader(): void {
		$suffix  = bin2hex( random_bytes( 4 ) );
		$base    = 'WP_CLI_Opaque_Bundled_Base_' . $suffix;
		$derived = 'WP_CLI_Opaque_Community_Child_' . $suffix;
		$tmp_dir = sys_get_temp_dir() . '/wp-cli-lazy-opaque-' . $suffix;
		mkdir( $tmp_dir . '/bundle', 0777, true );
		mkdir( $tmp_dir . '/package', 0777, true );

		file_put_contents(
			$tmp_dir . "/bundle/{$base}.php",
			"<?php\nabstract class {$base} extends WP_CLI_Command {\n\tconst SOURCE = 'bundle';\n}\n"
		);
		file_put_contents(
			$tmp_dir . "/package/{$base}.php",
			"<?php\nabstract class {$base} extends WP_CLI_Command {\n\tconst SOURCE = 'stale-package';\n}\n"
		);
		file_put_contents(
			$tmp_dir . "/package/{$derived}.php",
			"<?php\nclass {$derived} extends {$base} {\n\tpublic function check() {}\n}\n"
		);

		$package_loader = new ClassLoader();
		$package_loader->addClassMap(
			[
				$base    => $tmp_dir . "/package/{$base}.php",
				$derived => $tmp_dir . "/package/{$derived}.php",
			]
		);
		$package_loader->register( true );

		$bundle_loader = new ClassLoader();
		$bundle_loader->addClassMap(
			[
				$base => $tmp_dir . "/bundle/{$base}.php",
			]
		);
		$bundle_loader->register( true );

		$opaque_autoloader = static function () {
			// Unrelated plugin/theme custom autoloader.
		};
		spl_autoload_register( $opaque_autoloader, true, true );

		$before_autoloaders = spl_autoload_functions();

		try {
			$parent = new CompositeCommand( WP_CLI::get_root_command(), 'lazy-parent', new DocParser( '' ) );
			// @phpstan-ignore argument.type
			$command = new LazyCommand( $parent, 'community-opaque', $derived, $package_loader );
			$command->materialize();

			$this->assertSame(
				'bundle',
				constant( "{$derived}::SOURCE" ),
				'An unrelated opaque autoloader ahead of the pinned loader must not promote the package loader ahead of the bundle loader.'
			);
			$this->assertSame( $before_autoloaders, spl_autoload_functions() );
		} finally {
			spl_autoload_unregister( $opaque_autoloader );
			$bundle_loader->unregister();
			$package_loader->unregister();

			foreach ( [
				$tmp_dir . "/bundle/{$base}.php",
				$tmp_dir . "/package/{$base}.php",
				$tmp_dir . "/package/{$derived}.php",
			] as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			foreach ( [ $tmp_dir . '/bundle', $tmp_dir . '/package', $tmp_dir ] as $dir ) {
				if ( is_dir( $dir ) ) {
					rmdir( $dir );
				}
			}
		}
	}

	public function test_materialize_restores_autoloaders_after_exception(): void {
		$suffix  = bin2hex( random_bytes( 4 ) );
		$cls     = 'WP_CLI_Throwing_Lazy_' . $suffix;
		$tmp_dir = sys_get_temp_dir() . '/wp-cli-lazy-throw-' . $suffix;
		mkdir( $tmp_dir . '/pinned', 0777, true );
		mkdir( $tmp_dir . '/competing', 0777, true );

		file_put_contents(
			$tmp_dir . "/pinned/{$cls}.php",
			"<?php\nthrow new RuntimeException( 'load failed' );\n"
		);
		file_put_contents(
			$tmp_dir . "/competing/{$cls}.php",
			"<?php\nclass {$cls} extends WP_CLI_Command {}\n"
		);

		$pinned_loader = new ClassLoader();
		$pinned_loader->addClassMap( [ $cls => $tmp_dir . "/pinned/{$cls}.php" ] );
		$pinned_loader->register( true );

		$competing_loader = new ClassLoader();
		$competing_loader->addClassMap( [ $cls => $tmp_dir . "/competing/{$cls}.php" ] );
		$competing_loader->register( true );

		$before_autoloaders = spl_autoload_functions();

		try {
			$parent = new CompositeCommand( WP_CLI::get_root_command(), 'lazy-parent', new DocParser( '' ) );
			// @phpstan-ignore argument.type
			$command = new LazyCommand( $parent, 'throwing', $cls, $pinned_loader );

			try {
				$command->materialize();
				$this->fail( 'Expected RuntimeException from class load.' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'load failed', $e->getMessage() );
			}

			$this->assertSame( $before_autoloaders, spl_autoload_functions() );
		} finally {
			$competing_loader->unregister();
			$pinned_loader->unregister();

			foreach ( [ $tmp_dir . "/pinned/{$cls}.php", $tmp_dir . "/competing/{$cls}.php" ] as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			foreach ( [ $tmp_dir . '/pinned', $tmp_dir . '/competing', $tmp_dir ] as $dir ) {
				if ( is_dir( $dir ) ) {
					rmdir( $dir );
				}
			}
		}
	}

	public function test_get_subcommand_names_and_longdesc_do_not_materialize_lazy_children(): void {
		$parent = new CompositeCommand( WP_CLI::get_root_command(), 'lazy-names-parent', new DocParser( '' ) );
		// @phpstan-ignore argument.type
		$lazy_b = new LazyCommand( $parent, 'bravo', 'WP_CLI_Never_Materialized_Bravo' );
		// @phpstan-ignore argument.type
		$lazy_a = new LazyCommand( $parent, 'alpha', 'WP_CLI_Never_Materialized_Alpha' );

		$parent->add_subcommand( 'bravo', $lazy_b );
		$parent->add_subcommand( 'alpha', $lazy_a );

		$this->assertSame( [ 'alpha', 'bravo' ], $parent->get_subcommand_names() );
		$this->assertInstanceOf( LazyCommand::class, $parent->get_registered_subcommand( 'alpha' ) );
		$this->assertInstanceOf( LazyCommand::class, $parent->get_registered_subcommand( 'bravo' ) );

		// Rendering longdesc/global params must not materialize lazy subcommands either.
		$longdesc = $parent->get_longdesc();
		$this->assertNotSame( '', $longdesc );
		$this->assertInstanceOf( LazyCommand::class, $parent->get_registered_subcommand( 'alpha' ) );
		$this->assertInstanceOf( LazyCommand::class, $parent->get_registered_subcommand( 'bravo' ) );
	}
}
