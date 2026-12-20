<?php

namespace WP_CLI\Loggers;

use cli\Colors;
use WP_CLI;
use WP_CLI\Runner;

/**
 * Base logger class
 *
 * @method void error( string $message )
 * @method void error_multi_line( array<int, string> $message_lines )
 */
abstract class Base {

	/**
	 * Optional stream overrides used inside forked worker children.
	 *
	 * @var resource|null
	 */
	private static $stdout_override = null;

	/**
	 * @var resource|null
	 */
	private static $stderr_override = null;

	/**
	 * @var bool
	 */
	protected $in_color = false;

	/**
	 * Overrides the destination streams for STDOUT and STDERR writes.
	 *
	 * @param resource|null $stdout Stream replacing STDOUT, or null to restore default.
	 * @param resource|null $stderr Stream replacing STDERR, or null to restore default.
	 * @return void
	 */
	public static function set_streams( $stdout = null, $stderr = null ) {
		self::$stdout_override = is_resource( $stdout ) ? $stdout : null;
		self::$stderr_override = is_resource( $stderr ) ? $stderr : null;
	}

	/**
	 * Resolves a stream handle, substituting worker overrides for STDOUT/STDERR when active.
	 *
	 * @param resource $handle Target stream handle.
	 * @return resource
	 */
	public static function resolve_stream( $handle ) {
		if ( null !== self::$stdout_override && defined( 'STDOUT' ) && STDOUT === $handle ) {
			return self::$stdout_override;
		}
		if ( null !== self::$stderr_override && defined( 'STDERR' ) && STDERR === $handle ) {
			return self::$stderr_override;
		}

		return $handle;
	}

	/**
	 * Informational message.
	 *
	 * @param string $message Message to write.
	 * @param bool   $newline Optional. Whether to append a newline. Default true.
	 * @return void
	 */
	abstract public function info( $message, $newline = true );

	/**
	 * Success message.
	 *
	 * @param string $message Message to write.
	 * @return void
	 */
	abstract public function success( $message );

	/**
	 * Warning message.
	 *
	 * @param string $message Message to write.
	 * @return void
	 */
	abstract public function warning( $message );

	/**
	 * Retrieve the runner instance from the base CLI object. This facilitates
	 * unit testing, where the WP_CLI instance isn't available
	 *
	 * @return Runner Instance of the runner class
	 */
	protected function get_runner() {
		return WP_CLI::get_runner();
	}

	/**
	 * Write a message to STDERR, prefixed with "Debug: ".
	 *
	 * @param string $message Message to write.
	 * @param string|bool $group Organize debug message to a specific group.
	 * Use `false` for no group.
	 * @return void
	 */
	public function debug( $message, $group = false ) {
		static $start_time = null;
		if ( null === $start_time ) {
			$start_time = microtime( true );
		}
		$debug = $this->get_runner()->config['debug'];
		if ( ! $debug ) {
			return;
		}
		if ( true !== $debug && $group !== $debug ) {
			return;
		}
		$time   = round( microtime( true ) - ( defined( 'WP_CLI_START_MICROTIME' ) ? WP_CLI_START_MICROTIME : $start_time ), 3 );
		$prefix = 'Debug';
		if ( $group && true === $debug ) {
			$prefix = 'Debug (' . $group . ')';
		}
		$this->_line( "$message ({$time}s)", $prefix, '%B', STDERR );
	}

	/**
	 * Write a string to a resource.
	 *
	 * @param resource $handle Commonly STDOUT or STDERR.
	 * @param string $str Message to write.
	 * @return void
	 */
	protected function write( $handle, $str ) {
		fwrite( self::resolve_stream( $handle ), $str );
	}

	/**
	 * Output one line of message to a resource.
	 *
	 * @param string $message Message to write.
	 * @param string $label Prefix message with a label.
	 * @param string $color Colorize label with a given color.
	 * @param resource $handle Resource to write to. Defaults to STDOUT.
	 * @return void
	 */
	protected function _line( $message, $label, $color, $handle = STDOUT ) { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Used in third party extensions.
		if ( class_exists( 'cli\Colors' ) ) {
			$label = Colors::colorize( "$color$label:%n", $this->in_color );
		} else {
			$label = "$label:";
		}
		$this->write( $handle, "$label $message\n" );
	}
}
