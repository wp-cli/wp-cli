<?php
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Ignoring test doubles.

use WP_CLI\Bootstrap\BootstrapState;
use WP_CLI\Bootstrap\IncludeFallbackAutoloader;
use WP_CLI\Bootstrap\RegisterDeferredCommands;
use WP_CLI\Bootstrap\RegisterFrameworkCommands;
use WP_CLI\Dispatcher\CommandFactory;
use WP_CLI\Dispatcher\CommandNamespace;
use WP_CLI\Dispatcher\CompositeCommand;
use WP_CLI\Dispatcher\LazyCommand;
use WP_CLI\Dispatcher\RootCommand;
use WP_CLI\Tests\TestCase;

class CommandBundledTest extends TestCase {

	/**
	 * Temporary directories created during tests.
	 *
	 * @var string[]
	 */
	private $temp_dirs = [];

	/**
	 * Command names registered on the global root command to clean up in tear_down().
	 *
	 * @var string[]
	 */
	private $registered_commands = [
		'bundled-group',
		'bundled-closure',
		'bundled-ns',
		'deferred-parent',
		'fake-core',
		'fake-doctor',
		'fake-custom',
	];

	public function set_up(): void {
		parent::set_up();

		WP_CLI::set_registering_bundled( false );

		$root = WP_CLI::get_root_command();
		foreach ( $this->registered_commands as $name ) {
			$root->remove_subcommand( $name );
		}
	}

	public function tear_down(): void {
		WP_CLI::set_registering_bundled( false );

		$root = WP_CLI::get_root_command();
		foreach ( $this->registered_commands as $name ) {
			$root->remove_subcommand( $name );
		}

		// Clear any deferred additions left over by tests.
		$deferred = WP_CLI::get_deferred_additions();
		foreach ( array_keys( $deferred ) as $name ) {
			WP_CLI::remove_deferred_addition( (string) $name );
		}

		foreach ( $this->temp_dirs as $dir ) {
			$this->remove_directory( $dir );
		}
		$this->temp_dirs = [];

		parent::tear_down();
	}

	public function test_commands_are_not_bundled_by_default(): void {
		$root = new RootCommand();

		$closure_cmd = CommandFactory::create(
			'custom-closure',
			static function () {},
			$root
		);
		$this->assertFalse( $closure_cmd->is_bundled() );

		$composite_cmd = CommandFactory::create(
			'custom-group',
			WP_CLI_CommandBundledTest_Sample_Command::class,
			$root
		);
		$this->assertFalse( $composite_cmd->is_bundled() );
		$subcommands = $composite_cmd->get_subcommands();
		$this->assertArrayHasKey( 'alpha', $subcommands );
		$this->assertFalse( $subcommands['alpha']->is_bundled() );

		$namespace_cmd = CommandFactory::create(
			'custom-ns',
			WP_CLI_CommandBundledTest_Sample_Namespace::class,
			$root
		);
		$this->assertFalse( $namespace_cmd->is_bundled() );
	}

	public function test_commands_registered_while_registering_bundled_are_marked_bundled(): void {
		WP_CLI::set_registering_bundled( true );
		try {
			WP_CLI::add_command( 'bundled-group', WP_CLI_CommandBundledTest_Sample_Command::class );
			WP_CLI::add_command( 'bundled-closure', static function () {} );
			WP_CLI::add_command( 'bundled-ns', WP_CLI_CommandBundledTest_Sample_Namespace::class );
		} finally {
			WP_CLI::set_registering_bundled( false );
		}

		// Register a third-party subcommand inside the bundled group and override a bundled subcommand.
		WP_CLI::add_command( 'bundled-group custom-sub', static function () {} );
		WP_CLI::add_command( 'bundled-group beta', static function () {} );

		$root = WP_CLI::get_root_command();

		$args  = [ 'bundled-group' ];
		$group = $root->find_subcommand( $args );
		$this->assertInstanceOf( CompositeCommand::class, $group );
		$this->assertTrue( $group->is_bundled() );

		$subcommands = $group->get_subcommands();
		$this->assertTrue( $subcommands['alpha']->is_bundled() );
		$this->assertFalse( $subcommands['custom-sub']->is_bundled() );
		$this->assertFalse( $subcommands['beta']->is_bundled() );

		$closure_args = [ 'bundled-closure' ];
		$closure      = $root->find_subcommand( $closure_args );
		$this->assertInstanceOf( CompositeCommand::class, $closure );
		$this->assertTrue( $closure->is_bundled() );

		$ns_args = [ 'bundled-ns' ];
		$ns      = $root->find_subcommand( $ns_args );
		$this->assertInstanceOf( CommandNamespace::class, $ns );
		$this->assertTrue( $ns->is_bundled() );
	}

	public function test_lazy_command_preserves_bundled_state_before_and_after_materialization(): void {
		$root = new RootCommand();

		$lazy = new LazyCommand(
			$root,
			'lazy-bundled',
			WP_CLI_CommandBundledTest_Sample_Command::class,
			null,
			true
		);
		$this->assertTrue( $lazy->is_bundled() );

		// Add a third-party extension class to the same lazy command.
		$lazy->add_class( WP_CLI_CommandBundledTest_Extension_Command::class, null, false );
		$this->assertFalse( $lazy->is_bundled() );

		$materialized = $lazy->materialize();
		$this->assertInstanceOf( CompositeCommand::class, $materialized );
		$this->assertFalse( $materialized->is_bundled() );

		$subcommands = $materialized->get_subcommands();
		// Untouched subcommand from the bundled class stays bundled; overridden and new ones are not.
		$this->assertTrue( $subcommands['alpha']->is_bundled() );
		$this->assertFalse( $subcommands['beta']->is_bundled() );
		$this->assertFalse( $subcommands['gamma']->is_bundled() );
	}

	public function test_deferred_bundled_command_preserves_bundled_state(): void {
		WP_CLI::set_registering_bundled( true );
		try {
			WP_CLI::add_command( 'deferred-parent bundled-child', static function () {} );
		} finally {
			WP_CLI::set_registering_bundled( false );
		}

		WP_CLI::add_command( 'deferred-parent custom-child', static function () {} );

		// Replay deferred commands after registering_bundled is false again.
		$step = new RegisterDeferredCommands();
		$step->add_deferred_commands();

		$root        = WP_CLI::get_root_command();
		$parent_args = [ 'deferred-parent' ];
		$parent      = $root->find_subcommand( $parent_args );
		$this->assertInstanceOf( CompositeCommand::class, $parent );
		$this->assertTrue( $parent->is_bundled() );

		$subcommands = $parent->get_subcommands();
		$this->assertTrue( $subcommands['bundled-child']->is_bundled() );
		$this->assertFalse( $subcommands['custom-child']->is_bundled() );
	}

	public function test_register_framework_commands_marks_cli_commands_as_bundled(): void {
		$step = new RegisterFrameworkCommands();
		$step->process( new BootstrapState() );

		$this->assertFalse( WP_CLI::is_registering_bundled() );

		$root     = WP_CLI::get_root_command();
		$cli_args = [ 'cli' ];
		$cli      = $root->find_subcommand( $cli_args );
		if ( false !== $cli ) {
			$this->assertTrue( $cli->is_bundled() );
		} else {
			// In repeated test runs `include_once` may already have loaded php/commands/cli.php;
			// verify at least that RegisterFrameworkCommands resets the registering flag cleanly.
			$this->assertFalse( WP_CLI::is_registering_bundled() );
		}
	}

	public function test_include_fallback_autoloader_distinguishes_bundled_and_third_party_composer_packages(): void {
		$tmp        = $this->create_temp_dir();
		$vendor_dir = $tmp . '/vendor';

		mkdir( $vendor_dir . '/composer', 0700, true );
		mkdir( $vendor_dir . '/wp-cli/core-command', 0700, true );
		mkdir( $vendor_dir . '/wp-cli/doctor-command', 0700, true );
		mkdir( $vendor_dir . '/acme/custom-command', 0700, true );

		file_put_contents(
			$vendor_dir . '/composer/installed.json',
			json_encode(
				[
					'packages' => [
						[
							'name'         => 'wp-cli/core-command',
							'install-path' => '../wp-cli/core-command',
							'extra'        => [
								'bundled' => true,
							],
						],
						[
							'name'         => 'wp-cli/doctor-command',
							'install-path' => '../wp-cli/doctor-command',
							'extra'        => [
								'commands' => [ 'doctor' ],
							],
						],
						[
							'name'         => 'acme/custom-command',
							'install-path' => '../acme/custom-command',
						],
					],
				]
			)
		);

		$bundled_file = $vendor_dir . '/wp-cli/core-command/core-command.php';
		$doctor_file  = $vendor_dir . '/wp-cli/doctor-command/doctor-command.php';
		$custom_file  = $vendor_dir . '/acme/custom-command/custom-command.php';

		file_put_contents( $bundled_file, "<?php\nWP_CLI::add_command( 'fake-core', static function () {} );\n" );
		file_put_contents( $doctor_file, "<?php\nWP_CLI::add_command( 'fake-doctor', static function () {} );\n" );
		file_put_contents( $custom_file, "<?php\nWP_CLI::add_command( 'fake-custom', static function () {} );\n" );

		$dirs = IncludeFallbackAutoloader::get_bundled_package_dirs( $vendor_dir );
		$this->assertTrue( IncludeFallbackAutoloader::is_path_in_directories( $bundled_file, $dirs ) );
		$this->assertFalse( IncludeFallbackAutoloader::is_path_in_directories( $doctor_file, $dirs ) );
		$this->assertFalse( IncludeFallbackAutoloader::is_path_in_directories( $custom_file, $dirs ) );

		$file_id_1 = 'test_bundled_' . bin2hex( random_bytes( 4 ) );
		$file_id_2 = 'test_doctor_' . bin2hex( random_bytes( 4 ) );
		$file_id_3 = 'test_custom_' . bin2hex( random_bytes( 4 ) );

		file_put_contents(
			$vendor_dir . '/composer/autoload_files.php',
			sprintf(
				"<?php\nreturn [\n\t%s => %s,\n\t%s => %s,\n\t%s => %s,\n];\n",
				var_export( $file_id_1, true ),
				var_export( $bundled_file, true ),
				var_export( $file_id_2, true ),
				var_export( $doctor_file, true ),
				var_export( $file_id_3, true ),
				var_export( $custom_file, true )
			)
		);

		// Simulate Composer's autoload.php reading autoload_files.php while respecting $__composer_autoload_files.
		file_put_contents(
			$vendor_dir . '/autoload.php',
			"<?php\n\$files = require __DIR__ . '/composer/autoload_files.php';\nforeach ( \$files as \$id => \$file ) {\n\tif ( empty( \$GLOBALS['__composer_autoload_files'][ \$id ] ) ) {\n\t\t\$GLOBALS['__composer_autoload_files'][ \$id ] = true;\n\t\trequire \$file;\n\t}\n}\n"
		);

		$autoloader_path = $vendor_dir . '/autoload.php';
		$step            = new IncludeFallbackAutoloader();
		$method          = new ReflectionMethod( IncludeFallbackAutoloader::class, 'load_composer_autoloader' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}
		$method->invoke( $step, $autoloader_path );

		$this->assertFalse( WP_CLI::is_registering_bundled() );

		$root = WP_CLI::get_root_command();

		$core_args = [ 'fake-core' ];
		$core_cmd  = $root->find_subcommand( $core_args );
		$this->assertInstanceOf( CompositeCommand::class, $core_cmd );
		$this->assertTrue( $core_cmd->is_bundled() );

		$doctor_args = [ 'fake-doctor' ];
		$doctor_cmd  = $root->find_subcommand( $doctor_args );
		$this->assertInstanceOf( CompositeCommand::class, $doctor_cmd );
		$this->assertFalse( $doctor_cmd->is_bundled() );

		$custom_args = [ 'fake-custom' ];
		$custom_cmd  = $root->find_subcommand( $custom_args );
		$this->assertInstanceOf( CompositeCommand::class, $custom_cmd );
		$this->assertFalse( $custom_cmd->is_bundled() );
	}

	/**
	 * Create a temporary directory and register it for cleanup.
	 *
	 * @return string
	 */
	private function create_temp_dir() {
		$dir = sys_get_temp_dir() . '/wp-cli-bundled-test-' . bin2hex( random_bytes( 6 ) );
		mkdir( $dir, 0700, true );
		$this->temp_dirs[] = $dir;
		return $dir;
	}

	/**
	 * Recursively remove a directory.
	 *
	 * @param string $dir Directory path.
	 * @return void
	 */
	private function remove_directory( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = scandir( $dir );
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $dir . '/' . $item;
				if ( is_dir( $path ) ) {
					$this->remove_directory( $path );
				} else {
					unlink( $path );
				}
			}
		}

		rmdir( $dir );
	}
}

/**
 * Sample command class used by CommandBundledTest.
 */
class WP_CLI_CommandBundledTest_Sample_Command extends WP_CLI_Command {

	/**
	 * Alpha subcommand.
	 *
	 * @return void
	 */
	public function alpha() {}

	/**
	 * Beta subcommand.
	 *
	 * @return void
	 */
	public function beta() {}
}

/**
 * Sample third-party extension class used to test mixed lazy command materialization.
 */
class WP_CLI_CommandBundledTest_Extension_Command extends WP_CLI_Command {

	/**
	 * Overridden beta subcommand.
	 *
	 * @return void
	 */
	public function beta() {}

	/**
	 * New gamma subcommand.
	 *
	 * @return void
	 */
	public function gamma() {}
}

/**
 * Sample command namespace used by CommandBundledTest.
 */
class WP_CLI_CommandBundledTest_Sample_Namespace extends CommandNamespace {
}
