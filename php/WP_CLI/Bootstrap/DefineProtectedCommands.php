<?php

namespace WP_CLI\Bootstrap;

/**
 * Class DefineProtectedCommands.
 *
 * Define the commands that are "protected", meaning that they shouldn't be able
 * to break due to extension code.
 *
 * @package WP_CLI\Bootstrap
 */
final class DefineProtectedCommands implements BootstrapStep {

	/**
	 * Process this single bootstrapping step.
	 *
	 * @param BootstrapState $state Contextual state to pass into the step.
	 *
	 * @return BootstrapState Modified state to pass to the next step.
	 */
	public function process( BootstrapState $state ) {
		$runner = new RunnerInstance();

		if ( self::is_protected_command( (array) $runner()->arguments ) ) {
			$state->setValue( BootstrapState::IS_PROTECTED_COMMAND, true );
		}

		return $state;
	}

	/**
	 * Determine whether the given positional arguments invoke a protected command.
	 *
	 * Callers must pass the converted arguments (after `Runner::back_compat_conversions()`)
	 * so trust gating and bootstrap protection always agree.
	 *
	 * @param array<int, string> $arguments Positional command arguments.
	 * @return bool
	 */
	public static function is_protected_command( array $arguments ): bool {
		$current_command = implode( ' ', $arguments );

		foreach ( self::get_protected_commands() as $command ) {
			if ( 0 === strpos( $current_command, $command ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the list of protected commands.
	 *
	 * @return string[]
	 */
	public static function get_protected_commands(): array {
		return [
			'cli info',
			'package',
		];
	}
}
