<?php

use WP_CLI\Bootstrap\RegisterDeferredCommands;
use WP_CLI\Tests\TestCase;

class DeferredCommandsTest extends TestCase {

	public function test_deferred_command_registers_invoke_hooks_only_once_and_clears_queue(): void {
		$parent_name = 'deferred-parent-' . bin2hex( random_bytes( 4 ) );
		$cmd_name    = "{$parent_name} sub";

		$counts = new class() {
			/** @var int */
			public $before = 0;
			/** @var int */
			public $after = 0;
		};

		$added = WP_CLI::add_command(
			$cmd_name,
			static function () {},
			[
				'before_invoke' => static function () use ( $counts ) {
					++$counts->before;
				},
				'after_invoke'  => static function () use ( $counts ) {
					++$counts->after;
				},
			]
		);

		$this->assertFalse( $added, 'Command with missing parent should be deferred.' );
		$this->assertArrayHasKey( $cmd_name, WP_CLI::get_deferred_additions() );

		// Hooks must not be registered while the command is still deferred.
		$hooks_prop = new \ReflectionProperty( WP_CLI::class, 'hooks' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$hooks_prop->setAccessible( true );
		}
		/** @var array<string, mixed> $hooks */
		$hooks = $hooks_prop->getValue();
		$this->assertArrayNotHasKey( "before_invoke:{$cmd_name}", $hooks );
		$this->assertArrayNotHasKey( "after_invoke:{$cmd_name}", $hooks );

		// Running add_deferred_commands() multiple times (bootstrap + before_run_command)
		// must clear the deferred queue and register hooks only once.
		$step = new RegisterDeferredCommands();
		$step->add_deferred_commands();
		$this->assertArrayNotHasKey( $cmd_name, WP_CLI::get_deferred_additions() );

		$step->add_deferred_commands();

		WP_CLI::do_hook( "before_invoke:{$cmd_name}" );
		WP_CLI::do_hook( "after_invoke:{$cmd_name}" );
		$this->assertSame( 1, $counts->before, 'before_invoke hook must run only once.' );
		$this->assertSame( 1, $counts->after, 'after_invoke hook must run only once.' );
	}

	public function test_late_parent_registration_preserves_deferred_subcommand_and_single_hooks(): void {
		$parent_name = 'late-parent-' . bin2hex( random_bytes( 4 ) );
		$cmd_name    = "{$parent_name} sub";

		$state = new class() {
			/** @var string */
			public $ran = '';
			/** @var int */
			public $before = 0;
			/** @var int */
			public $after = 0;
		};

		WP_CLI::add_command(
			$cmd_name,
			static function () use ( $state ) {
				$state->ran = 'deferred';
			},
			[
				'before_invoke' => static function () use ( $state ) {
					++$state->before;
				},
				'after_invoke'  => static function () use ( $state ) {
					++$state->after;
				},
			]
		);

		// Bootstrap pass creates placeholder parent and attaches the deferred subcommand.
		$step = new RegisterDeferredCommands();
		$step->add_deferred_commands();

		// Later, a plugin registers the real parent class with a same-named `sub` method.
		$parent_obj = new class( $state ) {
			/** @var object */
			private $state;

			/** @param object $state */
			public function __construct( $state ) {
				$this->state = $state;
			}

			public function sub(): void {
				// @phpstan-ignore property.notFound
				$this->state->ran = 'plugin';
			}
		};

		WP_CLI::add_command( $parent_name, $parent_obj );

		// Look up and invoke the resolved `sub` subcommand.
		$root   = WP_CLI::get_root_command();
		$parent = $root->get_registered_subcommand( $parent_name );
		$this->assertInstanceOf( \WP_CLI\Dispatcher\CompositeCommand::class, $parent );
		$sub = $parent->get_registered_subcommand( 'sub' );
		$this->assertInstanceOf( \WP_CLI\Dispatcher\Subcommand::class, $sub );

		$sub->invoke( [], [], [] );

		$this->assertSame( 'deferred', $state->ran, 'Deferred subcommand must keep precedence over late-registered parent method.' );
		$this->assertSame( 1, $state->before, 'before_invoke hook must run only once.' );
		$this->assertSame( 1, $state->after, 'after_invoke hook must run only once.' );
	}
}
