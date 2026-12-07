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
}
