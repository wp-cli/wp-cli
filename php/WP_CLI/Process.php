<?php

namespace WP_CLI;

use RuntimeException;

/**
 * Run a system process, and learn what happened.
 */
class Process {
	/**
	 * @var string The full command to execute by the system.
	 */
	private $command;

	/**
	 * @var string|null The path of the working directory for the process or NULL if not specified (defaults to current working directory).
	 */
	private $cwd;

	/**
	 * @var array<string, string>|null Environment variables to set when running the command.
	 */
	private $env;

	/**
	 * @var array<int, resource|list<string>> Descriptor spec for `proc_open()`.
	 */
	private static $descriptors = [
		0 => STDIN,
		1 => [ 'pipe', 'w' ],
		2 => [ 'pipe', 'w' ],
	];

	/**
	 * @var bool Whether to log run time info or not.
	 */
	public static $log_run_times = false;

	/**
	 * @var array<string, array{0: float, 1: int}> Array of process run time info, keyed by process command, each a 2-element array containing run time and run count.
	 */
	public static $run_times = [];

	/**
	 * @param string                    $command Command to execute.
	 * @param string|null               $cwd     Directory to execute the command in.
	 * @param array<string, string>|null $env     Environment variables to set when running the command.
	 *
	 * @return Process
	 */
	public static function create( $command, $cwd = null, $env = [] ) {
		$proc = new self();

		$proc->command = $command;
		$proc->cwd     = $cwd;
		$proc->env     = $env;

		return $proc;
	}

	private function __construct() {}

	/**
	 * Run the command.
	 *
	 * @return ProcessRun
	 */
	public function run() {
		Utils\check_proc_available( 'Process::run' );

		$start_time = microtime( true );

		/**
		 * @var array<int, resource> $pipes
		 */
		$pipes = [];
		if ( Utils\is_windows() ) {
			// On Windows, leaving pipes open can cause hangs.
			// Redirect output to files and close stdin.
			$stdout_file = tempnam( sys_get_temp_dir(), 'behat-stdout-' );
			$stderr_file = tempnam( sys_get_temp_dir(), 'behat-stderr-' );
			$descriptors = [
				0 => [ 'pipe', 'r' ],
				1 => [ 'file', $stdout_file, 'a' ],
				2 => [ 'file', $stderr_file, 'a' ],
			];
			$proc        = Utils\proc_open_compat( $this->command, $descriptors, $pipes, $this->cwd, $this->env );
			if ( $proc && isset( $pipes[0] ) ) {
				fclose( $pipes[0] );
			}

			$return_code = $proc ? proc_close( $proc ) : -1;
			$stdout      = (string) file_get_contents( $stdout_file );
			$stderr      = (string) file_get_contents( $stderr_file );
			unlink( $stdout_file );
			unlink( $stderr_file );

			// Normalize line endings.
			$stdout = str_replace( "\r\n", "\n", $stdout );
			$stderr = str_replace( "\r\n", "\n", $stderr );
		} else {
			$descriptors    = self::$descriptors;
			$descriptors[2] = self::stderr_descriptor();
			$proc           = Utils\proc_open_compat( $this->command, $descriptors, $pipes, $this->cwd, $this->env );
			if ( $proc ) {
				list( $stdout, $stderr, $return_code ) = self::finish_capture( $proc, $pipes, $descriptors[2] );
			} else {
				$stdout      = '';
				$stderr      = '';
				$return_code = -1;
			}
		}

		$run_time = microtime( true ) - $start_time;

		if ( self::$log_run_times ) {
			if ( ! isset( self::$run_times[ $this->command ] ) ) {
				self::$run_times[ $this->command ] = [ 0, 0 ];
			}
			self::$run_times[ $this->command ][0] += $run_time;
			++self::$run_times[ $this->command ][1];
		}

		return new ProcessRun(
			[
				'stdout'      => $stdout,
				'stderr'      => $stderr,
				'return_code' => $return_code,
				'command'     => $this->command,
				'cwd'         => $this->cwd,
				'env'         => $this->env,
				'run_time'    => $run_time,
			]
		);
	}

	/**
	 * Spool stderr when the parent cannot drain two pipes concurrently.
	 *
	 * @internal
	 * @return resource|list<string>
	 */
	public static function stderr_descriptor() {
		if ( ! Utils\is_windows() && ( function_exists( 'stream_select' ) || function_exists( 'stream_set_blocking' ) ) ) {
			return [ 'pipe', 'w' ];
		}

		$file = tmpfile();
		if ( false === $file ) {
			throw new RuntimeException( 'Cannot create temporary file for stderr.' );
		}

		return $file;
	}

	/**
	 * Wait for the child before reading spooled stderr. It may close stdout early.
	 * The file is read at direct child exit. A detached descendant that writes
	 * later is outside this capture window.
	 *
	 * @internal
	 * @param resource              $proc  Child process.
	 * @param array<int, resource>  $pipes Output pipes.
	 * @param resource|list<string> $error Stderr descriptor.
	 * @return array{0: string, 1: string, 2: int}
	 */
	public static function finish_capture( $proc, $pipes, $error ) {
		list( $stdout, $stderr ) = self::read_pipes( $pipes );
		$code                    = proc_close( $proc );
		if ( is_resource( $error ) ) {
			rewind( $error );
			$stderr = (string) stream_get_contents( $error );
			fclose( $error );
		}
		return [ $stdout, $stderr, $code ];
	}

	/**
	 * Read stdout and stderr pipes concurrently to avoid pipe-buffer deadlocks,
	 * then close both pipes.
	 *
	 * On Unix systems, reading stdout to EOF before reading stderr deadlocks if
	 * the child process fills the stderr pipe buffer while stdout is still open.
	 *
	 * @internal
	 *
	 * @param array<int, resource> $pipes Pipes array populated by `proc_open()`.
	 * @return array{0: string, 1: string} Captured `[ $stdout, $stderr ]`.
	 */
	public static function read_pipes( $pipes ) {
		$stdout = '';
		$stderr = '';

		$is_windows   = Utils\is_windows();
		$can_select   = ! $is_windows && function_exists( 'stream_select' );
		$can_nonblock = ! $is_windows && function_exists( 'stream_set_blocking' );

		/** @var array<int, resource> $streams */
		$streams = [];
		foreach ( [ 1, 2 ] as $fd ) {
			if ( isset( $pipes[ $fd ] ) ) {
				if ( $can_nonblock ) {
					stream_set_blocking( $pipes[ $fd ], false );
				}
				$streams[ $fd ] = $pipes[ $fd ];
			}
		}

		while ( $can_select && ! empty( $streams ) ) {
			$read   = $streams;
			$write  = null;
			$except = null;

			$select_error = null;
			// Capture warnings locally (e.g. EINTR or FD_SETSIZE) so custom error handlers
			// cannot abort pipe draining and we do not depend on error_get_last().
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			set_error_handler(
				static function ( $errno, $errstr ) use ( &$select_error ) {
					$select_error = $errstr;
					return true;
				}
			);
			try {
				$ready = stream_select( $read, $write, $except, null );
			} finally {
				restore_error_handler();
			}

			if ( false === $ready ) {
				if ( is_string( $select_error ) && false !== stripos( $select_error, 'interrupted system call' ) ) {
					continue;
				}
				break;
			}

			foreach ( $read as $stream ) {
				$fd = array_search( $stream, $streams, true );
				if ( false === $fd ) {
					continue;
				}

				$chunk = fread( $stream, 8192 );
				if ( is_string( $chunk ) && '' !== $chunk ) {
					if ( 1 === $fd ) {
						$stdout .= $chunk;
					} else {
						$stderr .= $chunk;
					}
				}

				if ( false === $chunk || feof( $stream ) ) {
					fclose( $stream );
					unset( $streams[ $fd ] );
				}
			}
		}

		if ( $can_nonblock ) {
			// Drain any remaining non-blocking streams concurrently via polling to avoid deadlocks.
			while ( ! empty( $streams ) ) {
				$made_progress = false;
				foreach ( $streams as $fd => $stream ) {
					$chunk = fread( $stream, 8192 );
					if ( is_string( $chunk ) && '' !== $chunk ) {
						$made_progress = true;
						if ( 1 === $fd ) {
							$stdout .= $chunk;
						} else {
							$stderr .= $chunk;
						}
					}
					if ( false === $chunk || feof( $stream ) ) {
						fclose( $stream );
						unset( $streams[ $fd ] );
						$made_progress = true;
					}
				}
				if ( ! $made_progress ) {
					usleep( 1000 );
				}
			}
		} else {
			// On Windows, or when neither non-blocking mode nor a working stream_select()
			// is available, already-opened pipes cannot be multiplexed without blocking.
			foreach ( $streams as $fd => $stream ) {
				$remaining = (string) stream_get_contents( $stream );
				fclose( $stream );
				if ( 1 === $fd ) {
					$stdout .= $remaining;
				} else {
					$stderr .= $remaining;
				}
			}
		}

		return [ $stdout, $stderr ];
	}

	/**
	 * Run the command, but throw an Exception on error.
	 *
	 * @return ProcessRun
	 */
	public function run_check() {
		$r = $this->run();

		if ( $r->return_code ) {
			throw new RuntimeException( $r );
		}

		return $r;
	}

	/**
	 * Run the command, but throw an Exception on error.
	 * Same as `run_check()` above, but checks the correct stderr.
	 *
	 * @return ProcessRun
	 */
	public function run_check_stderr() {
		$r = $this->run();

		if ( $r->return_code ) {
			throw new RuntimeException( $r );
		}

		if ( ! empty( $r->stderr ) ) {
			// If the only thing that STDERR caught was the Requests deprecated message, ignore it.
			// This is a temporary fix until we have a better solution for dealing with Requests
			// as a dependency shared between WP Core and WP-CLI.
			// Requests 2.0.0-2.0.5 (e.g. WP 6.2) said "Request library"; 2.0.6+ says "Requests library".
			$stderr_lines = array_filter( explode( "\n", $r->stderr ) );
			if ( 1 === count( $stderr_lines ) ) {
				$stderr_line = reset( $stderr_lines );
				if (
					false !== strpos(
						$stderr_line,
						'The PSR-0 `Requests_...` class names in the Requests library are deprecated.'
					)
					|| false !== strpos(
						$stderr_line,
						'The PSR-0 `Requests_...` class names in the Request library are deprecated.'
					)
				) {
					return $r;
				}
			}

			throw new RuntimeException( $r );
		}

		return $r;
	}
}
