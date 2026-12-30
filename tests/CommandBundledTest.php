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
		'deferred-bundled-parent',
		'deferred-overwrite-parent',
		'fake-core',
		'fake-doctor',
		'fake-custom',
		'fake-root',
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

	public function test_lazy_command_ignores_later_command_namespace_for_bundled_identity(): void {
		$root = new RootCommand();

		$lazy = new LazyCommand(
			$root,
			'lazy-bundled-ns',
			WP_CLI_CommandBundledTest_Sample_Command::class,
			null,
			true
		);
		$lazy->add_class( WP_CLI_CommandBundledTest_Sample_Namespace::class, null, false );

		$this->assertTrue( $lazy->is_bundled(), 'Later CommandNamespace must not clear bundled identity before materialization.' );

		$materialized = $lazy->materialize();
		$this->assertInstanceOf( CompositeCommand::class, $materialized );
		$this->assertTrue( $materialized->is_bundled(), 'Materialized command must remain bundled.' );
	}

	public function test_deferred_bundled_command_preserves_bundled_state_across_multiple_replays(): void {
		WP_CLI::set_registering_bundled( true );
		try {
			WP_CLI::add_command( 'deferred-parent bundled-child', static function () {} );
		} finally {
			WP_CLI::set_registering_bundled( false );
		}

		WP_CLI::add_command( 'deferred-parent custom-child', static function () {} );

		// Replay deferred commands twice after registering_bundled is false again.
		$step = new RegisterDeferredCommands();
		$step->add_deferred_commands();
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

	public function test_unbundled_deferred_child_stays_unbundled_when_bundled_parent_registers(): void {
		// Unbundled child registered before its bundled parent loads.
		WP_CLI::add_command( 'deferred-bundled-parent custom-sub', static function () {} );

		WP_CLI::set_registering_bundled( true );
		try {
			WP_CLI::add_command( 'deferred-bundled-parent', WP_CLI_CommandBundledTest_Sample_Command::class );
			$this->assertTrue( WP_CLI::is_registering_bundled(), 'Enclosing bundled scope must remain active after deferred callback.' );
		} finally {
			WP_CLI::set_registering_bundled( false );
		}

		$root        = WP_CLI::get_root_command();
		$parent_args = [ 'deferred-bundled-parent' ];
		$parent      = $root->find_subcommand( $parent_args );
		$this->assertInstanceOf( CompositeCommand::class, $parent );
		$this->assertTrue( $parent->is_bundled() );

		$subcommands = $parent->get_subcommands();
		$this->assertTrue( $subcommands['alpha']->is_bundled() );
		$this->assertFalse( $subcommands['custom-sub']->is_bundled() );
	}

	public function test_unbundled_deferred_command_overwrites_earlier_bundled_provenance(): void {
		WP_CLI::set_registering_bundled( true );
		try {
			WP_CLI::add_command( 'deferred-overwrite-parent sub', static function () {} );
		} finally {
			WP_CLI::set_registering_bundled( false );
		}

		// Replace the deferred command with an unbundled one before the parent exists.
		WP_CLI::add_command( 'deferred-overwrite-parent sub', static function () {} );

		$step = new RegisterDeferredCommands();
		$step->add_deferred_commands();

		$root        = WP_CLI::get_root_command();
		$parent_args = [ 'deferred-overwrite-parent' ];
		$parent      = $root->find_subcommand( $parent_args );
		$this->assertInstanceOf( CompositeCommand::class, $parent );
		$this->assertFalse( $parent->is_bundled() );

		$subcommands = $parent->get_subcommands();
		$this->assertFalse( $subcommands['sub']->is_bundled() );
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

		// Root package is wp-cli/wp-cli itself; vendor dependencies must NOT inherit its bundled status.
		file_put_contents(
			$tmp . '/composer.json',
			json_encode( [ 'name' => 'wp-cli/wp-cli' ] )
		);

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

		$root_file    = $tmp . '/root-command.php';
		$bundled_file = $vendor_dir . '/wp-cli/core-command/core-command.php';
		$doctor_file  = $vendor_dir . '/wp-cli/doctor-command/doctor-command.php';
		$custom_file  = $vendor_dir . '/acme/custom-command/custom-command.php';

		file_put_contents( $root_file, "<?php\nWP_CLI::add_command( 'fake-root', static function () {} );\n" );
		file_put_contents( $bundled_file, "<?php\nWP_CLI::add_command( 'fake-core', static function () {} );\n" );
		file_put_contents( $doctor_file, "<?php\nWP_CLI::add_command( 'fake-doctor', static function () {} );\n" );
		file_put_contents( $custom_file, "<?php\nWP_CLI::add_command( 'fake-custom', static function () {} );\n" );

		$package_map = IncludeFallbackAutoloader::get_package_bundled_map( $vendor_dir );
		$this->assertTrue( IncludeFallbackAutoloader::is_path_bundled( $root_file, $package_map ) );
		$this->assertTrue( IncludeFallbackAutoloader::is_path_bundled( $bundled_file, $package_map ) );
		$this->assertFalse( IncludeFallbackAutoloader::is_path_bundled( $doctor_file, $package_map ) );
		$this->assertFalse( IncludeFallbackAutoloader::is_path_bundled( $custom_file, $package_map ) );

		$file_id_0 = 'test_root_' . bin2hex( random_bytes( 4 ) );
		$file_id_1 = 'test_bundled_' . bin2hex( random_bytes( 4 ) );
		$file_id_2 = 'test_doctor_' . bin2hex( random_bytes( 4 ) );
		$file_id_3 = 'test_custom_' . bin2hex( random_bytes( 4 ) );

		file_put_contents(
			$vendor_dir . '/composer/autoload_files.php',
			sprintf(
				"<?php\nreturn [\n\t%s => %s,\n\t%s => %s,\n\t%s => %s,\n\t%s => %s,\n];\n",
				var_export( $file_id_0, true ),
				var_export( $root_file, true ),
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

		// Verify entering with registering_bundled = true restores true on exit.
		WP_CLI::set_registering_bundled( true );
		try {
			$method->invoke( $step, $autoloader_path );
			$this->assertTrue( WP_CLI::is_registering_bundled(), 'load_composer_autoloader() must restore the previous bundled flag.' );
		} finally {
			WP_CLI::set_registering_bundled( false );
		}

		$root = WP_CLI::get_root_command();

		$root_args = [ 'fake-root' ];
		$root_cmd  = $root->find_subcommand( $root_args );
		$this->assertInstanceOf( CompositeCommand::class, $root_cmd );
		$this->assertTrue( $root_cmd->is_bundled() );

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

	public function test_third_party_registration_hook_preserves_unbundled_provenance_inside_bundled_scope(): void {
		$parent_name  = 'hook-bundled-parent-' . bin2hex( random_bytes( 4 ) );
		$sibling_name = 'hook-bundled-sibling-' . bin2hex( random_bytes( 4 ) );

		// Third-party hook registered while registering_bundled is false.
		WP_CLI::add_hook(
			"after_add_command:{$parent_name}",
			static function () use ( $parent_name ) {
				WP_CLI::add_command( "{$parent_name} custom-from-hook", static function () {} );
			}
		);

		WP_CLI::set_registering_bundled( true );
		try {
			WP_CLI::add_command( $parent_name, WP_CLI_CommandBundledTest_Sample_Command::class );
			// Enclosing bundled scope must be restored after the hook ran.
			$this->assertTrue( WP_CLI::is_registering_bundled() );
			WP_CLI::add_command( $sibling_name, static function () {} );
		} finally {
			WP_CLI::set_registering_bundled( false );
		}

		$root        = WP_CLI::get_root_command();
		$parent_args = [ $parent_name ];
		$parent      = $root->find_subcommand( $parent_args );
		$this->assertInstanceOf( CompositeCommand::class, $parent );
		$this->assertTrue( $parent->is_bundled() );

		$subcommands = $parent->get_subcommands();
		$this->assertTrue( $subcommands['alpha']->is_bundled() );
		$this->assertArrayHasKey( 'custom-from-hook', $subcommands );
		$this->assertFalse( $subcommands['custom-from-hook']->is_bundled() );

		$sibling_args = [ $sibling_name ];
		$sibling      = $root->find_subcommand( $sibling_args );
		$this->assertInstanceOf( CompositeCommand::class, $sibling );
		$this->assertTrue( $sibling->is_bundled() );

		$root->remove_subcommand( $parent_name );
		$root->remove_subcommand( $sibling_name );
	}

	public function test_include_fallback_autoloader_stops_replaying_deferred_files_after_exception(): void {
		$tmp        = $this->create_temp_dir();
		$vendor_dir = $tmp . '/vendor';

		mkdir( $vendor_dir . '/composer', 0700, true );
		mkdir( $vendor_dir . '/acme/failing-pkg', 0700, true );
		mkdir( $vendor_dir . '/acme/dependent-pkg', 0700, true );

		$failing_file   = $vendor_dir . '/acme/failing-pkg/fail.php';
		$dependent_file = $vendor_dir . '/acme/dependent-pkg/dep.php';
		$later_cmd_name = 'never-loaded-' . bin2hex( random_bytes( 4 ) );

		file_put_contents( $failing_file, "<?php\nthrow new \\RuntimeException( 'boom' );\n" );
		file_put_contents( $dependent_file, sprintf( "<?php\nWP_CLI::add_command( %s, static function () {} );\n", var_export( $later_cmd_name, true ) ) );

		$file_id_1 = 'test_fail_' . bin2hex( random_bytes( 4 ) );
		$file_id_2 = 'test_dep_' . bin2hex( random_bytes( 4 ) );

		file_put_contents(
			$vendor_dir . '/composer/autoload_files.php',
			sprintf(
				"<?php\nreturn [\n\t%s => %s,\n\t%s => %s,\n];\n",
				var_export( $file_id_1, true ),
				var_export( $failing_file, true ),
				var_export( $file_id_2, true ),
				var_export( $dependent_file, true )
			)
		);

		file_put_contents(
			$vendor_dir . '/autoload.php',
			"<?php\n\$files = require __DIR__ . '/composer/autoload_files.php';\nforeach ( \$files as \$id => \$file ) {\n\tif ( empty( \$GLOBALS['__composer_autoload_files'][ \$id ] ) ) {\n\t\t\$GLOBALS['__composer_autoload_files'][ \$id ] = true;\n\t\trequire \$file;\n\t}\n}\n"
		);

		$prev_logger = WP_CLI::get_logger();
		$logger      = new class() extends \WP_CLI\Loggers\Execution {
			/**
			 * @param string      $message
			 * @param string|bool $group
			 * @return void
			 */
			public function debug( $message, $group = false ) {}
		};
		WP_CLI::set_logger( $logger );

		$step   = new IncludeFallbackAutoloader();
		$method = new ReflectionMethod( IncludeFallbackAutoloader::class, 'load_composer_autoloader' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		try {
			$method->invoke( $step, $vendor_dir . '/autoload.php' );
		} finally {
			WP_CLI::set_logger( $prev_logger );
		}

		$this->assertStringContainsString( 'boom', $logger->stderr );
		$this->assertFalse( WP_CLI::is_registering_bundled() );

		$root = WP_CLI::get_root_command();
		$this->assertFalse( $root->get_registered_subcommand( $later_cmd_name ), 'Later deferred files must not run after an autoload file throws an exception.' );
	}

	public function test_lazy_command_is_bundled_loads_shadowed_classes_in_registration_order(): void {
		$tmp        = $this->create_temp_dir();
		$class_name = 'WP_CLI_ShadowedBundledOrder_' . bin2hex( random_bytes( 4 ) );

		mkdir( $tmp . '/project', 0700, true );
		mkdir( $tmp . '/bundled', 0700, true );

		$project_file = $tmp . '/project/' . $class_name . '.php';
		$bundled_file = $tmp . '/bundled/' . $class_name . '.php';

		file_put_contents(
			$project_file,
			"<?php\nclass {$class_name} extends WP_CLI_Command {\n\tpublic static \$origin = 'project';\n\tpublic function run() {}\n}\n"
		);
		file_put_contents(
			$bundled_file,
			"<?php\nclass {$class_name} extends WP_CLI_Command {\n\tpublic static \$origin = 'bundled';\n\tpublic function run() {}\n}\n"
		);

		$project_loader = new \Composer\Autoload\ClassLoader();
		$project_loader->addClassMap( [ $class_name => $project_file ] );
		$project_loader->register( true );

		$bundled_loader = new \Composer\Autoload\ClassLoader();
		$bundled_loader->addClassMap( [ $class_name => $bundled_file ] );
		$bundled_loader->register( true );

		try {
			$root = new RootCommand();
			/** @var class-string $class_name */
			$lazy = new LazyCommand( $root, 'shadowed-order', $class_name, $project_loader, false );
			$lazy->add_class( $class_name, $bundled_loader, true );

			$this->assertTrue( $lazy->is_bundled() );
			$this->assertSame( 'project', $class_name::$origin, 'Inspecting is_bundled() must load the first registered loader before later loaders.' );

			$materialized = $lazy->materialize();
			$this->assertInstanceOf( CompositeCommand::class, $materialized );
			$this->assertTrue( $materialized->is_bundled() );
			$this->assertSame( 'project', $class_name::$origin );
		} finally {
			$bundled_loader->unregister();
			$project_loader->unregister();
		}
	}

	public function test_is_early_bundled_autoload_caller_recognizes_running_phar_files(): void {
		$phar_vendor  = 'phar:///usr/local/bin/wp-cli.phar/vendor';
		$alias_vendor = 'phar://wp-cli.phar/vendor';
		$running_phar = 'phar:///usr/local/bin/wp-cli.phar';

		$this->assertTrue(
			IncludeFallbackAutoloader::is_early_bundled_autoload_caller(
				'phar:///usr/local/bin/wp-cli.phar/vendor/wp-cli/core-command/core-command.php',
				$phar_vendor,
				$running_phar
			)
		);

		// When WP_CLI_VENDOR_DIR uses the Phar alias (`phar://wp-cli.phar/vendor`),
		// callers reported with the physical Phar path must still match via Phar::running( true ).
		$this->assertTrue(
			IncludeFallbackAutoloader::is_early_bundled_autoload_caller(
				'phar:///usr/local/bin/wp-cli.phar/vendor/wp-cli/core-command/core-command.php',
				$alias_vendor,
				$running_phar
			)
		);

		$this->assertTrue(
			IncludeFallbackAutoloader::is_early_bundled_autoload_caller(
				'phar://wp-cli.phar/vendor/wp-cli/core-command/core-command.php',
				$alias_vendor,
				$running_phar
			)
		);

		$this->assertFalse(
			IncludeFallbackAutoloader::is_early_bundled_autoload_caller(
				'phar://wp-cli.phar/php/class-wp-cli.php',
				$alias_vendor,
				$running_phar
			)
		);

		$this->assertFalse(
			IncludeFallbackAutoloader::is_early_bundled_autoload_caller(
				'phar:///usr/local/bin/wp-cli.phar/php/class-wp-cli.php',
				$alias_vendor,
				$running_phar
			)
		);

		$this->assertFalse(
			IncludeFallbackAutoloader::is_early_bundled_autoload_caller(
				'/tmp/check-bundled.php',
				$alias_vendor,
				$running_phar
			)
		);

		$this->assertFalse(
			IncludeFallbackAutoloader::is_early_bundled_autoload_caller(
				'phar:///tmp/other-tool.phar/vendor/acme/custom-command/custom.php',
				$alias_vendor,
				$running_phar
			)
		);
	}

	public function test_early_bundled_hook_callback_preserves_bundled_provenance_after_fallback_loads(): void {
		$hook_name       = 'early_bundled_hook_' . bin2hex( random_bytes( 4 ) );
		$cmd_name        = 'early-bundled-from-hook-' . bin2hex( random_bytes( 4 ) );
		$parent_cmd_name = 'early-bundled-cmd-' . bin2hex( random_bytes( 4 ) );
		$invoke_cmd_name = 'early-bundled-from-invoke-' . bin2hex( random_bytes( 4 ) );
		$tmp             = $this->create_temp_dir();
		$file            = $tmp . '/early-bundled-hook.php';

		file_put_contents(
			$file,
			sprintf(
				"<?php\nWP_CLI::add_hook( %s, static function () {\n\tWP_CLI::add_command( %s, static function () {} );\n} );\nWP_CLI::add_command(\n\t%s,\n\tstatic function () {},\n\t[\n\t\t'before_invoke' => static function () {\n\t\t\tWP_CLI::add_command( %s, static function () {} );\n\t\t},\n\t]\n);\n",
				var_export( $hook_name, true ),
				var_export( $cmd_name, true ),
				var_export( $parent_cmd_name, true ),
				var_export( $invoke_cmd_name, true )
			)
		);

		$resolved_file = realpath( $file );
		$normalized    = str_replace( '\\', '/', false !== $resolved_file ? $resolved_file : $file );

		$loaded_prop = new ReflectionProperty( IncludeFallbackAutoloader::class, 'loaded' );
		$cache_prop  = new ReflectionProperty( IncludeFallbackAutoloader::class, 'early_bundled_files_cache' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$loaded_prop->setAccessible( true );
			// @phpstan-ignore method.deprecated
			$cache_prop->setAccessible( true );
		}

		$prev_loaded = $loaded_prop->getValue();
		/** @var array<string, array<string, true>> $prev_cache */
		$prev_cache = $cache_prop->getValue();
		$vendor_key = defined( 'WP_CLI_VENDOR_DIR' ) ? rtrim( WP_CLI_VENDOR_DIR, '/\\' ) : '';
		$prev_files = $GLOBALS['__composer_autoload_files'] ?? null;

		try {
			$loaded_prop->setValue( null, false );
			$new_cache                               = $prev_cache;
			$new_cache[ $vendor_key ][ $normalized ] = true;
			$cache_prop->setValue( null, $new_cache );
			$autoload_files                    = is_array( $prev_files ) ? $prev_files : [];
			$autoload_files['test_early_hook'] = true;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Composer's file-load registry.
			$GLOBALS['__composer_autoload_files'] = $autoload_files;

			// Require the simulated early-loaded bundled file while registering_bundled is false.
			require $file;

			// Now simulate IncludeFallbackAutoloader completing, disabling early-caller inference.
			$loaded_prop->setValue( null, true );

			// Firing both the direct hook and before_invoke hook later must still register commands as bundled.
			WP_CLI::do_hook( $hook_name );
			WP_CLI::do_hook( "before_invoke:{$parent_cmd_name}" );

			$root     = WP_CLI::get_root_command();
			$cmd_args = [ $cmd_name ];
			$cmd      = $root->find_subcommand( $cmd_args );
			$this->assertInstanceOf( CompositeCommand::class, $cmd );
			$this->assertTrue( $cmd->is_bundled() );

			$invoke_args = [ $invoke_cmd_name ];
			$invoke_cmd  = $root->find_subcommand( $invoke_args );
			$this->assertInstanceOf( CompositeCommand::class, $invoke_cmd );
			$this->assertTrue( $invoke_cmd->is_bundled() );

			$root->remove_subcommand( $cmd_name );
			$root->remove_subcommand( $parent_cmd_name );
			$root->remove_subcommand( $invoke_cmd_name );
		} finally {
			$loaded_prop->setValue( null, $prev_loaded );
			$cache_prop->setValue( null, $prev_cache );
			if ( null === $prev_files ) {
				unset( $GLOBALS['__composer_autoload_files'] );
			} else {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restoring Composer's file-load registry.
				$GLOBALS['__composer_autoload_files'] = $prev_files;
			}
		}
	}

	public function testCachedBundledFileFlagsTracksCustomVendorRootComposer(): void {
		$root_dir   = $this->create_temp_dir();
		$cache_dir  = $this->create_temp_dir();
		$vendor_dir = $root_dir . '/deps/vendor';
		mkdir( $vendor_dir . '/composer', 0700, true );

		$root_file = $root_dir . '/command.php';
		file_put_contents( $root_file, "<?php\n" );
		file_put_contents( $vendor_dir . '/composer/installed.json', json_encode( [ 'packages' => [] ] ) );
		file_put_contents(
			$vendor_dir . '/composer/installed.php',
			'<?php return ' . var_export(
				[
					'root' => [
						'name'         => 'wp-cli/test-root',
						'install_path' => $root_dir,
					],
				],
				true
			) . ";\n"
		);
		file_put_contents(
			$vendor_dir . '/composer/autoload_files.php',
			'<?php return ' . var_export( [ 'root_file_id' => $root_file ], true ) . ";\n"
		);

		$root_composer = $root_dir . '/composer.json';
		file_put_contents(
			$root_composer,
			json_encode(
				[
					'name'  => 'wp-cli/test-root',
					'extra' => [ 'bundled' => false ],
				]
			)
		);
		$base_mtime = time() - 20;
		touch( $root_composer, $base_mtime );

		$method = new ReflectionMethod( IncludeFallbackAutoloader::class, 'get_cached_bundled_file_flags' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		$prev_cache_dir = getenv( 'WP_CLI_CACHE_DIR' );
		putenv( 'WP_CLI_CACHE_DIR=' . $cache_dir );

		try {
			$deferred = [ 'root_file_id' => $root_file ];

			// First call computes flags and writes cache file.
			$flags_first = $method->invoke( null, $vendor_dir, $deferred );
			$this->assertSame( [ 'root_file_id' => false ], $flags_first );

			$cache_files = glob( $cache_dir . '/autoload-bundled-*.json' );
			$this->assertIsArray( $cache_files );
			$this->assertCount( 1, $cache_files );

			// Second call hits the cached JSON file cleanly.
			$flags_cached = $method->invoke( null, $vendor_dir, $deferred );
			$this->assertSame( [ 'root_file_id' => false ], $flags_cached );

			// Updating only the real root composer.json (not deps/composer.json) must bust the cache.
			file_put_contents(
				$root_composer,
				json_encode(
					[
						'name'  => 'wp-cli/test-root',
						'extra' => [ 'bundled' => true ],
					]
				)
			);
			touch( $root_composer, $base_mtime + 10 );
			clearstatcache();

			$flags_updated = $method->invoke( null, $vendor_dir, $deferred );
			$this->assertSame( [ 'root_file_id' => true ], $flags_updated );
		} finally {
			if ( false === $prev_cache_dir ) {
				putenv( 'WP_CLI_CACHE_DIR' );
			} else {
				putenv( 'WP_CLI_CACHE_DIR=' . $prev_cache_dir );
			}
		}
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
