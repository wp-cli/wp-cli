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
		$tmp_dir = sys_get_temp_dir() . '/wp-cli-lazy-parent-' . uniqid( '', true );
		mkdir( $tmp_dir . '/pinned', 0777, true );
		mkdir( $tmp_dir . '/competing', 0777, true );

		file_put_contents(
			$tmp_dir . '/pinned/WP_CLI_Lazy_Base_Fixture.php',
			"<?php\nabstract class WP_CLI_Lazy_Base_Fixture extends WP_CLI_Command {\n\tconst EXPECTED = 'pinned';\n}\n"
		);
		file_put_contents(
			$tmp_dir . '/pinned/WP_CLI_Lazy_Derived_Fixture.php',
			"<?php\nclass WP_CLI_Lazy_Derived_Fixture extends WP_CLI_Lazy_Base_Fixture {\n\tpublic function check() {}\n}\n"
		);
		file_put_contents(
			$tmp_dir . '/competing/WP_CLI_Lazy_Base_Fixture.php',
			"<?php\nabstract class WP_CLI_Lazy_Base_Fixture extends WP_CLI_Command {}\n"
		);
		file_put_contents(
			$tmp_dir . '/competing/WP_CLI_Lazy_Derived_Fixture.php',
			"<?php\nclass WP_CLI_Lazy_Derived_Fixture extends WP_CLI_Lazy_Base_Fixture {\n\tpublic function check() {}\n}\n"
		);

		$pinned_loader = new ClassLoader();
		$pinned_loader->addClassMap(
			[
				'WP_CLI_Lazy_Base_Fixture'    => $tmp_dir . '/pinned/WP_CLI_Lazy_Base_Fixture.php',
				'WP_CLI_Lazy_Derived_Fixture' => $tmp_dir . '/pinned/WP_CLI_Lazy_Derived_Fixture.php',
			]
		);
		$pinned_loader->register( true );

		$competing_loader = new ClassLoader();
		$competing_loader->addClassMap(
			[
				'WP_CLI_Lazy_Base_Fixture'    => $tmp_dir . '/competing/WP_CLI_Lazy_Base_Fixture.php',
				'WP_CLI_Lazy_Derived_Fixture' => $tmp_dir . '/competing/WP_CLI_Lazy_Derived_Fixture.php',
			]
		);
		$competing_loader->register( true );

		try {
			$parent = new CompositeCommand( WP_CLI::get_root_command(), 'lazy-parent', new DocParser( '' ) );
			// @phpstan-ignore argument.type
			$command = new LazyCommand( $parent, 'derived', 'WP_CLI_Lazy_Derived_Fixture', $pinned_loader );
			$command->materialize();

			$this->assertTrue(
				defined( 'WP_CLI_Lazy_Derived_Fixture::EXPECTED' ),
				'Parent class should be loaded from the pinned ClassLoader, not a later-prepended loader.'
			);
			$this->assertSame( 'pinned', constant( 'WP_CLI_Lazy_Derived_Fixture::EXPECTED' ) );
		} finally {
			$competing_loader->unregister();
			$pinned_loader->unregister();

			foreach ( [
				$tmp_dir . '/pinned/WP_CLI_Lazy_Base_Fixture.php',
				$tmp_dir . '/pinned/WP_CLI_Lazy_Derived_Fixture.php',
				$tmp_dir . '/competing/WP_CLI_Lazy_Base_Fixture.php',
				$tmp_dir . '/competing/WP_CLI_Lazy_Derived_Fixture.php',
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
}
