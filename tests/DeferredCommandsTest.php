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

	public function test_sibling_deferred_subcommands_both_reattach_on_late_parent_registration(): void {
		$parent_name = 'sibling-parent-' . bin2hex( random_bytes( 4 ) );

		$state = new class() {
			/** @var array<int, string> */
			public $ran = [];
			/** @var int */
			public $one_before = 0;
			/** @var int */
			public $two_before = 0;
		};

		WP_CLI::add_command(
			"{$parent_name} one",
			static function () use ( $state ) {
				$state->ran[] = 'deferred-one';
			},
			[
				'before_invoke' => static function () use ( $state ) {
					++$state->one_before;
				},
			]
		);

		WP_CLI::add_command(
			"{$parent_name} two",
			static function () use ( $state ) {
				$state->ran[] = 'deferred-two';
			},
			[
				'before_invoke' => static function () use ( $state ) {
					++$state->two_before;
				},
			]
		);

		$step = new RegisterDeferredCommands();
		$step->add_deferred_commands();

		$parent_obj = new class( $state ) {
			/** @var object */
			private $state;

			/** @param object $state */
			public function __construct( $state ) {
				$this->state = $state;
			}

			public function one(): void {
				// @phpstan-ignore property.notFound
				$this->state->ran[] = 'plugin-one';
			}

			public function two(): void {
				// @phpstan-ignore property.notFound
				$this->state->ran[] = 'plugin-two';
			}
		};

		WP_CLI::add_command( $parent_name, $parent_obj );

		$root   = WP_CLI::get_root_command();
		$parent = $root->get_registered_subcommand( $parent_name );
		$this->assertInstanceOf( \WP_CLI\Dispatcher\CompositeCommand::class, $parent );

		$one = $parent->get_registered_subcommand( 'one' );
		$two = $parent->get_registered_subcommand( 'two' );
		$this->assertInstanceOf( \WP_CLI\Dispatcher\Subcommand::class, $one );
		$this->assertInstanceOf( \WP_CLI\Dispatcher\Subcommand::class, $two );

		$one->invoke( [], [], [] );
		$two->invoke( [], [], [] );

		$this->assertSame( [ 'deferred-one', 'deferred-two' ], $state->ran );
		$this->assertSame( 1, $state->one_before );
		$this->assertSame( 1, $state->two_before );
	}

	public function test_nested_deferred_subcommand_reattaches_independently_for_each_parent(): void {
		$top_name = 'nested-top-' . bin2hex( random_bytes( 4 ) );
		$cmd_name = "{$top_name} group child";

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
				$state->ran = 'deferred-child';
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

		$step = new RegisterDeferredCommands();
		$step->add_deferred_commands();

		// Register the outer parent first (fires after_add_command:<top>).
		$top_obj = new class() {
			public function other(): void {}
		};
		WP_CLI::add_command( $top_name, $top_obj );

		// Later, register the inner parent with a same-named `child` method (fires after_add_command:<top> group).
		$group_obj = new class( $state ) {
			/** @var object */
			private $state;

			/** @param object $state */
			public function __construct( $state ) {
				$this->state = $state;
			}

			public function child(): void {
				// @phpstan-ignore property.notFound
				$this->state->ran = 'plugin-child';
			}
		};
		WP_CLI::add_command( "{$top_name} group", $group_obj );

		$root = WP_CLI::get_root_command();
		$top  = $root->get_registered_subcommand( $top_name );
		$this->assertInstanceOf( \WP_CLI\Dispatcher\CompositeCommand::class, $top );
		$group = $top->get_registered_subcommand( 'group' );
		$this->assertInstanceOf( \WP_CLI\Dispatcher\CompositeCommand::class, $group );
		$child = $group->get_registered_subcommand( 'child' );
		$this->assertInstanceOf( \WP_CLI\Dispatcher\Subcommand::class, $child );

		$child->invoke( [], [], [] );

		$this->assertSame( 'deferred-child', $state->ran, 'Inner parent registration must still reattach the deferred leaf subcommand.' );
		$this->assertSame( 1, $state->before, 'before_invoke hook must run only once.' );
		$this->assertSame( 1, $state->after, 'after_invoke hook must run only once.' );
	}

	public function test_unrelated_deferred_command_drained_during_replay_still_reattaches(): void {
		$first_parent  = 'replay-first-' . bin2hex( random_bytes( 4 ) );
		$second_parent = 'replay-second-' . bin2hex( random_bytes( 4 ) );
		$first_cmd     = "{$first_parent} one";
		$second_cmd    = "{$second_parent} two";

		$state = new class() {
			/** @var string */
			public $second_ran = '';
			/** @var bool */
			public $armed = false;
			/** @var bool */
			public $drained_during_replay = false;
		};

		WP_CLI::add_command(
			$first_cmd,
			static function () {}
		);

		$step = new RegisterDeferredCommands();
		$step->add_deferred_commands();

		// Queue an unrelated deferred command `q two` and drain it from a hook fired during `p one`'s replay.
		WP_CLI::add_command(
			$second_cmd,
			static function () use ( $state ) {
				$state->second_ran = 'deferred-two';
			}
		);

		WP_CLI::add_hook(
			"before_add_command:{$first_cmd}",
			static function () use ( $step, $state ) {
				if ( $state->armed && ! $state->drained_during_replay ) {
					$state->drained_during_replay = true;
					$step->add_deferred_commands();
				}
			}
		);

		$this->assertFalse( $state->drained_during_replay );
		$this->assertArrayHasKey( $second_cmd, WP_CLI::get_deferred_additions() );

		// Arm only right before registering the first parent so draining happens during `p one`'s replay.
		$state->armed = true;
		$first_obj    = new class() {
			public function one(): void {}
		};
		WP_CLI::add_command( $first_parent, $first_obj );
		$this->assertTrue( $state->drained_during_replay );
		$this->assertArrayNotHasKey( $second_cmd, WP_CLI::get_deferred_additions() );

		// Register the second parent defining `two`; `q two` must still reattach and keep precedence.
		$second_obj = new class( $state ) {
			/** @var object */
			private $state;

			/** @param object $state */
			public function __construct( $state ) {
				$this->state = $state;
			}

			public function two(): void {
				// @phpstan-ignore property.notFound
				$this->state->second_ran = 'plugin-two';
			}
		};
		WP_CLI::add_command( $second_parent, $second_obj );

		$root   = WP_CLI::get_root_command();
		$second = $root->get_registered_subcommand( $second_parent );
		$this->assertInstanceOf( \WP_CLI\Dispatcher\CompositeCommand::class, $second );
		$two = $second->get_registered_subcommand( 'two' );
		$this->assertInstanceOf( \WP_CLI\Dispatcher\Subcommand::class, $two );

		$two->invoke( [], [], [] );

		$this->assertSame( 'deferred-two', $state->second_ran );
	}
}
