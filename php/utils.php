<?php

// Utilities that do NOT depend on WordPress code.

namespace WP_CLI\Utils;

use ArrayIterator;
use cli;
use cli\progress\Bar;
use cli\Shell;
use Closure;
use Composer\Semver\Comparator;
use Composer\Semver\Semver;
use Exception;
use InvalidArgumentException;
use Iterator;
use Mustache\Engine as Mustache_Engine;
use ReflectionFunction;
use RuntimeException;
use WP_CLI;
use WP_CLI\ExitException;
use WP_CLI\Formatter;
use WP_CLI\Inflector;
use WP_CLI\Iterators\Transform;
use WP_CLI\NoOp;
use WP_CLI\Path;
use WP_CLI\Process;
use WP_CLI\RequestsLibrary;
use WpOrg\Requests\Response;

/**
 * File stream wrapper prefix for Phar archives.
 *
 * @var string
 */
const PHAR_STREAM_PREFIX = 'phar://';

/**
 * Regular expression pattern to match __FILE__ and __DIR__ constants.
 *
 * We try to be smart and only replace the constants when they are not within quotes.
 * Regular expressions being stateless, this is probably not 100% correct for edge cases.
 *
 * @see https://regex101.com/r/9hXp5d/11
 * @see https://stackoverflow.com/a/171499/933065
 *
 * @var string
 */
const FILE_DIR_PATTERN = '%(?>#.*?$)|(?>//.*?$)|(?>/\*.*?\*/)|(?>\'(?:(?=(\\\\?))\1.)*?\')|(?>"(?:(?=(\\\\?))\2.)*?")|(?<file>\b__FILE__\b)|(?<dir>\b__DIR__\b)%ms';

/**
 * Check if a certain path is within a Phar archive.
 *
 * If no path is provided, the function checks whether the current WP_CLI instance is
 * running from within a Phar archive.
 *
 * @deprecated 2.13.0 Use Path::inside_phar() instead.
 *
 * @param string|null $path Optional. Path to check. Defaults to null, which checks WP_CLI_ROOT.
 * @return bool Whether path is within a Phar archive.
 */
function inside_phar( $path = null ) {
	return Path::inside_phar( $path );
}

/**
 * Extract a file from a Phar archive.
 *
 * Files that need to be read by external programs have to be extracted from the Phar archive.
 * If the file is not within a Phar archive, the function returns the path unchanged.
 *
 * @param string $path Path to the file to extract.
 * @return string Path to the extracted file.
 */
function extract_from_phar( $path ) {
	if ( ! Path::inside_phar( $path ) ) {
		return $path;
	}

	$fname = Path::basename( $path );

	$tmp_path = make_temp_file( 'wp-cli-extract-from-phar-', "-$fname" );

	copy( $path, $tmp_path );

	register_shutdown_function(
		function () use ( $tmp_path ) {
			if ( file_exists( $tmp_path ) ) {
				unlink( $tmp_path );
			}
		}
	);

	return $tmp_path;
}

/**
 * Load dependencies.
 *
 * @return void|never
 */
function load_dependencies() {
	if ( Path::inside_phar() ) {
		if ( file_exists( WP_CLI_ROOT . '/vendor/autoload.php' ) ) {
			require WP_CLI_ROOT . '/vendor/autoload.php';
		} elseif ( file_exists( dirname( dirname( WP_CLI_ROOT ) ) . '/autoload.php' ) ) {
			require dirname( dirname( WP_CLI_ROOT ) ) . '/autoload.php';
		}
		return;
	}

	$has_autoload = false;

	foreach ( get_vendor_paths() as $vendor_path ) {
		if ( file_exists( $vendor_path . '/autoload.php' ) ) {
			require $vendor_path . '/autoload.php';
			$has_autoload = true;
			break;
		}
	}

	if ( ! $has_autoload ) {
		fwrite( STDERR, "Internal error: Can't find Composer autoloader.\nTry running: composer install\n" );
		// phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- Runs before the Composer autoloader and WP_CLI are available.
		exit( 3 );
	}
}

/**
 * Return vendor paths.
 *
 * @return array<string> List of paths.
 */
function get_vendor_paths() {
	$vendor_paths        = [
		WP_CLI_ROOT . '/../../../vendor',  // Part of a larger project / installed via Composer (preferred).
		WP_CLI_ROOT . '/vendor',           // Top-level project / installed as Git clone.
	];
	$maybe_composer_json = WP_CLI_ROOT . '/../../../composer.json';
	if ( file_exists( $maybe_composer_json ) && is_readable( $maybe_composer_json ) ) {
		/**
		 * @var object{config: object{'vendor-dir': string}} $composer
		 */
		$composer = json_decode( (string) file_get_contents( $maybe_composer_json ), false );
		if ( ! empty( $composer->config ) && ! empty( $composer->config->{'vendor-dir'} ) ) {
			array_unshift( $vendor_paths, WP_CLI_ROOT . '/../../../' . $composer->config->{'vendor-dir'} );
		}
	}
	return $vendor_paths;
}

/**
 * Load a file.
 *
 * Using require() directly inside a class grants access
 * to private methods to the loaded code, hence this wrapper helper.
 *
 * @param string $path
 * @return void
 */
function load_file( $path ) {
	require_once $path;
}

/**
 * Load a command.
 *
 * @param string $name
 * @return void
 */
function load_command( $name ) {
	$path = WP_CLI_ROOT . "/php/commands/$name.php";

	if ( is_readable( $path ) ) {
		$has_bundled_api  = is_callable( [ WP_CLI::class, 'is_registering_bundled' ] )
			&& is_callable( [ WP_CLI::class, 'set_registering_bundled' ] );
		$previous_bundled = $has_bundled_api && WP_CLI::is_registering_bundled();
		if ( $has_bundled_api ) {
			WP_CLI::set_registering_bundled( true );
		}

		try {
			include_once $path;
		} finally {
			if ( $has_bundled_api ) {
				WP_CLI::set_registering_bundled( $previous_bundled );
			}
		}
	}
}

/**
 * Like array_map(), except it returns a new iterator, instead of a modified array.
 *
 * Example:
 *
 *     $arr = array('Football', 'Socker');
 *
 *     $it = iterator_map($arr, 'strtolower', function($val) {
 *       return str_replace('foo', 'bar', $val);
 *     });
 *
 *     foreach ( $it as $val ) {
 *       var_dump($val);
 *     }
 *
 * @param array<mixed>|Iterator<int|string, mixed> $it     Either a plain array or another iterator.
 * @param callable                                ...$fns The function to apply to an element.
 * @return Iterator<int|string, mixed> An iterator that applies the given callback(s).
 */
function iterator_map( $it, ...$fns ) {
	if ( is_array( $it ) ) {
		$it = new ArrayIterator( $it );
	}

	if ( ! method_exists( $it, 'add_transform' ) ) {
		$it = new Transform( $it );
	}

	foreach ( $fns as $fn ) {
		/**
		 * @var Transform<int, mixed, mixed> $it
		 */
		$it->add_transform( $fn );
	}

	return $it;
}

/**
 * Check if a path is within open_basedir restrictions.
 *
 * This function compares paths using string operations to avoid triggering warnings
 * when checking paths that may be outside open_basedir restrictions.
 *
 * @param string $path The path to check (should be absolute).
 * @return bool True if the path is accessible (no open_basedir or within allowed paths), false otherwise.
 */
function is_path_within_open_basedir( $path ) {
	$open_basedir = ini_get( 'open_basedir' );
	if ( empty( $open_basedir ) ) {
		return true;
	}

	// Normalize the path to check and remove trailing slashes.
	$path = Path::normalize( $path );
	$path = rtrim( $path, '/\\' );

	$allowed_paths = explode( PATH_SEPARATOR, $open_basedir );
	foreach ( $allowed_paths as $allowed ) {
		if ( empty( $allowed ) ) {
			continue;
		}
		// Normalize the allowed path using realpath (allowed paths should be accessible).
		$real_allowed = realpath( $allowed );
		if ( false !== $real_allowed ) {
			$allowed = $real_allowed;
		}
		$allowed = Path::normalize( $allowed );
		$allowed = rtrim( $allowed, '/\\' );
		// Check if path starts with allowed directory.
		// On Windows, use case-insensitive comparison as filesystem paths are case-insensitive.
		$is_windows = is_windows();
		if ( $is_windows ) {
			if ( 0 === stripos( $path . '/', $allowed . '/' ) ) {
				return true;
			}
		} elseif ( 0 === strpos( $path . '/', $allowed . '/' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Search for file by walking up the directory tree until the first file is found or until $stop_check($dir) returns true.
 *
 * @param string|array<string> $files      The files (or file) to search for.
 * @param string|null          $dir        The directory to start searching from; defaults to CWD.
 * @param callable             $stop_check Function which is passed the current dir each time a directory level is traversed.
 * @return null|string Null if the file was not found.
 */
function find_file_upward( $files, $dir = null, $stop_check = null ) {
	$files = (array) $files;
	if ( is_null( $dir ) ) {
		$dir = getcwd();
	}
	// Normalize the directory path using string operations to avoid filesystem access
	// that could trigger open_basedir warnings
	if ( false !== $dir ) {
		$dir = Path::normalize( $dir );
	}
	while ( $dir && is_path_within_open_basedir( $dir ) && is_readable( $dir ) ) {
		// Stop walking up when the supplied callable returns true being passed the $dir
		if ( is_callable( $stop_check ) && call_user_func( $stop_check, $dir ) ) {
			return null;
		}

		foreach ( $files as $file ) {
			$path = $dir . DIRECTORY_SEPARATOR . $file;
			if ( file_exists( $path ) ) {
				return $path;
			}
		}

		$parent_dir = dirname( $dir );
		if ( empty( $parent_dir ) || $parent_dir === $dir ) {
			break;
		}
		$dir = $parent_dir;
	}
	return null;
}

/**
 * Determine whether a path is absolute.
 *
 * @deprecated 2.13.0 Use Path::is_absolute() instead.
 *
 * @param string $path
 * @return bool
 */
function is_path_absolute( $path ) {
	return Path::is_absolute( $path );
}

/**
 * Expand tilde (~) in path to home directory.
 *
 * Expands paths that start with ~ to the current user's home directory.
 * Only handles the current user's home directory (not ~username patterns).
 *
 * @deprecated 2.13.0 Use Path::expand_tilde() instead.
 *
 * @param string $path Path that may contain a tilde.
 * @return string Path with tilde expanded to home directory, or unchanged if tilde not at start or followed by username.
 */
function expand_tilde_path( $path ) {
	return Path::expand_tilde( $path );
}

/**
 * Escape a shell argument while preserving tilde expansion.
 *
 * This function is useful when passing paths to remote shells (e.g., via SSH)
 * where tilde expansion should occur on the remote system. Unlike escapeshellarg(),
 * this function allows tilde at the start of a path to be expanded by the remote shell.
 *
 * For paths starting with ~/: returns ~/ followed by the escaped remainder.
 * For all other paths: returns the fully escaped path using escapeshellarg().
 *
 * @param string $arg The argument to escape.
 * @return string The escaped argument.
 */
function escapeshellarg_preserve_tilde( $arg ) {
	// Check if argument starts with ~/
	if ( substr( $arg, 0, 2 ) === '~/' ) {
		// Extract everything after ~/
		$remainder = substr( $arg, 2 );
		// Return ~/ followed by the escaped remainder
		return '~/' . escapeshellarg( $remainder );
	}

	// For all other cases, use standard escapeshellarg
	return escapeshellarg( $arg );
}

/**
 * Composes positional arguments into a command string.
 *
 * @param array<scalar|null> $args Positional arguments to compose.
 * @return string
 */
function args_to_str( $args ) {
	return ' ' . implode( ' ', array_map( 'escapeshellarg', array_map( 'strval', $args ) ) );
}

/**
 * Composes associative arguments into a command string.
 *
 * @param array<string, mixed> $assoc_args Associative arguments to compose.
 * @param array<string> $sensitive_args Optional. Array of argument keys that should be masked.
 * @return string
 * @throws InvalidArgumentException If an argument key contains invalid characters.
 */
function assoc_args_to_str( $assoc_args, $sensitive_args = [] ) {
	$str = '';

	foreach ( $assoc_args as $key => $value ) {
		if ( ! preg_match( '/\A[a-zA-Z0-9_:\.-]+\z/', (string) $key ) ) {
			throw new InvalidArgumentException(
				sprintf(
					"Invalid associative argument key '%s'.",
					$key
				)
			);
		}

		if ( true === $value ) {
			$str .= " --$key";
		} elseif ( false === $value ) {
			$str .= " --no-$key";
		} elseif ( is_array( $value ) ) {
			foreach ( $value as $v ) {
				$str .= assoc_args_to_str(
					[
						$key => $v,
					],
					$sensitive_args
				);
			}
		} elseif ( in_array( $key, $sensitive_args, true ) ) {
			// Mask the value if this is a sensitive argument
			$str .= " --$key=" . escapeshellarg( '[REDACTED]' );
		} else {
			/**
			 * @var string|int $value
			 */
			$str .= " --$key=" . escapeshellarg( (string) $value );
		}
	}

	return $str;
}

/**
 * Given a template string and an arbitrary number of arguments,
 * returns the final command, with the parameters escaped.
 *
 * @param string $cmd
 * @param string ...$args
 * @return string
 */
function esc_cmd( $cmd, ...$args ) {
	if ( func_num_args() < 2 ) {
		trigger_error( 'esc_cmd() requires at least two arguments.', E_USER_WARNING );
	}

	return vsprintf( $cmd, array_map( 'escapeshellarg', $args ) );
}

/**
 * Gets path to WordPress configuration.
 *
 * @return string|false
 */
function locate_wp_config() {
	static $path;

	if ( null === $path ) {
		$path = false;

		$config_path = (string) getenv( 'WP_CONFIG_PATH' );

		if ( $config_path && file_exists( $config_path ) ) {
			$path = $config_path;
		} elseif ( file_exists( ABSPATH . 'wp-config.php' ) ) {
			$path = ABSPATH . 'wp-config.php';
		} elseif ( file_exists( dirname( ABSPATH ) . '/wp-config.php' ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) {
			$path = dirname( ABSPATH ) . '/wp-config.php';
		}

		if ( $path ) {
			$path = realpath( $path );
		}
	}

	return $path;
}

/**
 * Compare a WordPress version.
 *
 * @param string $since
 * @param string $operator
 * @return bool
 */
function wp_version_compare( $since, $operator ) {
	/**
	 * @var string $wp_version
	 */
	$wp_version = $GLOBALS['wp_version'];
	$wp_version = str_replace( '-src', '', $wp_version );
	$since      = str_replace( '-src', '', $since );
	return version_compare( $wp_version, $since, $operator );
}

/**
 * Render a collection of items as an ASCII table, JSON, CSV, YAML, list of ids, or count.
 *
 * Given a collection of items with a consistent data structure:
 *
 * ```
 * $items = array(
 *     array(
 *         'key'   => 'foo',
 *         'value'  => 'bar',
 *     )
 * );
 * ```
 *
 * Render `$items` as an ASCII table:
 *
 * ```
 * WP_CLI\Utils\format_items( 'table', $items, array( 'key', 'value' ) );
 *
 * # +-----+-------+
 * # | key | value |
 * # +-----+-------+
 * # | foo | bar   |
 * # +-----+-------+
 * ```
 *
 * Or render `$items` as YAML:
 *
 * ```
 * WP_CLI\Utils\format_items( 'yaml', $items, array( 'key', 'value' ) );
 *
 * # ---
 * # -
 * #   key: foo
 * #   value: bar
 * ```
 *
 * @access public
 * @category Output
 *
 * @param string               $format Format to use: 'table', 'json', 'csv', 'yaml', 'ids', 'count'.
 * @param iterable<mixed>      $items  An iterable of items to output.
 * @param array<string>|string $fields Named fields for each item of data. Can be array or comma-separated list.
 * @return void
 */
function format_items( $format, $items, $fields ) {
	$assoc_args = [
		'format' => $format,
		'fields' => $fields,
	];
	$formatter  = new Formatter( $assoc_args );
	$formatter->display_items( $items );
}

/**
 * Write data as CSV to a given file.
 *
 * @access public
 *
 * @param resource                           $fd      File descriptor.
 * @param array<string[]>|iterable<array<string, mixed>> $rows    Array of rows to output.
 * @param array<string>                      $headers List of CSV columns (optional).
 * @return void
 */
function write_csv( $fd, $rows, $headers = [] ) {
	if ( ! empty( $headers ) ) {
		// Escape the header cells only; rows are looked up by the original field names.
		fputcsv( $fd, array_map( __NAMESPACE__ . '\escape_csv_value', $headers ), ',', '"', '\\' );
	}

	/**
	 * @var string[] $row
	 */
	foreach ( $rows as $row ) {
		if ( ! empty( $headers ) ) {
			$row = pick_fields( $row, $headers );
		}

		/**
		 * @var string[] $row
		 * @var callable $callback
		 */

		$callback = __NAMESPACE__ . '\escape_csv_value';
		$row      = array_map( $callback, $row );
		fputcsv( $fd, array_values( $row ), ',', '"', '\\' );
	}
}

/**
 * Pick fields from an associative array or object.
 *
 * @param array<string|int, mixed>|object $item   Associative array or object to pick fields from.
 * @param array<int, string|int>          $fields List of fields to pick.
 * @return array<string|int, mixed>
 */
function pick_fields( $item, $fields ) {
	$values = [];

	if ( is_object( $item ) ) {
		foreach ( $fields as $field ) {
			$values[ $field ] = isset( $item->$field ) ? $item->$field : null;
		}
	} else {
		foreach ( $fields as $field ) {
			$values[ $field ] = isset( $item[ $field ] ) ? $item[ $field ] : null;
		}
	}

	return $values;
}

/**
 * Launch system's $EDITOR for the user to edit some text.
 *
 * @access public
 * @category Input
 *
 * @param string $input Some form of text to edit (e.g. post content).
 * @param string $title Title to display in the editor.
 * @param string $ext   Extension to use with the temp file.
 * @return string|bool  Edited text, if file is saved from editor; false, if no change to file.
 */
function launch_editor_for_input( $input, $title = 'WP-CLI', $ext = 'tmp' ) {

	check_proc_available( 'launch_editor_for_input' );

	$tmpdir = get_temp_dir();

	$created  = false;
	$attempts = 0;

	do {
		$tmpfile  = Path::basename( $title );
		$tmpfile  = preg_replace( '|\.[^.]*$|', '', $tmpfile );
		$tmpfile .= '-' . substr( md5( (string) mt_rand() ), 0, 6 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- no crypto and WP not loaded.
		$tmpfile  = $tmpdir . $tmpfile . '.' . $ext;

		// Restrict the file to its owner, as it can hold sensitive input.
		$old_umask = umask( 0177 );
		$fp        = @fopen( $tmpfile, 'xb' );
		umask( $old_umask );

		if ( $fp ) {
			$created = true;
			// A short write (e.g. on a full disk) must not leave a truncated file for the editor to open.
			if ( strlen( $input ) !== fwrite( $fp, $input ) ) {
				fclose( $fp );
				@unlink( $tmpfile );
				WP_CLI::error( 'Error writing to temporary file.' );
			}
			fclose( $fp );
			break;
		}
		$tmpfile = '';
		++$attempts;
	} while ( $attempts < 100 );

	if ( ! $created ) {
		WP_CLI::error( 'Error creating temporary file.' );
	}

	$editor = getenv( 'EDITOR' );
	if ( ! $editor ) {
		$editor = is_windows() ? 'notepad' : 'vi';
	}

	$descriptorspec = [ STDIN, STDOUT, STDERR ];
	$process        = proc_open_compat( "$editor " . escapeshellarg( $tmpfile ), $descriptorspec, $pipes );
	if ( $process ) {
		$r = proc_close( $process );
		if ( $r ) {
			WP_CLI::halt( $r );
		}
	}

	$output = file_get_contents( $tmpfile );

	unlink( $tmpfile );

	if ( $output === $input ) {
		return false;
	}

	return $output;
}

/**
 * @param string $raw_host MySQL host string, as defined in wp-config.php.
 *
 * @return array<string, string|int>
 */
function mysql_host_to_cli_args( $raw_host ) {
	$assoc_args = [];

	/**
	 * If the host string begins with 'p:' for a persistent db connection,
	 * replace 'p:' with nothing.
	 */
	if ( substr( $raw_host, 0, 2 ) === 'p:' ) {
		$raw_host = substr_replace( $raw_host, '', 0, 2 );
	}

	$host_parts = explode( ':', $raw_host );
	if ( count( $host_parts ) === 2 ) {
		list( $assoc_args['host'], $extra ) = $host_parts;
		$extra                              = trim( $extra );
		if ( is_numeric( $extra ) ) {
			$assoc_args['port']     = (int) $extra;
			$assoc_args['protocol'] = 'tcp';
		} elseif ( '' !== $extra ) {
			$assoc_args['socket'] = $extra;
		}
	} else {
		$assoc_args['host'] = $raw_host;
	}

	return $assoc_args;
}

/**
 * Run a MySQL command and optionally return the output.
 *
 * @since v2.5.0 Deprecated $descriptors argument.
 *
 * @param string                $cmd           Command to run.
 * @param array<string, string> $assoc_args    Associative array of arguments to use.
 * @param mixed                 $_             Deprecated. Former $descriptors argument.
 * @param bool                  $send_to_shell Optional. Whether to send STDOUT and STDERR
 *                                             immediately to the shell. Defaults to true.
 * @param bool                  $interactive   Optional. Whether MySQL is meant to be
 *                                             executed as an interactive process. Defaults
 *                                             to false.
 *
 * @return array {
 *     Associative array containing STDOUT and STDERR output.
 *
 *     @type string $stdout    Output that was sent to STDOUT.
 *     @type string $stderr    Output that was sent to STDERR.
 *     @type int    $exit_code Exit code of the process.
 * }
 * @phpstan-return array{0: string, 1: string, 2: int}
 */
function run_mysql_command( $cmd, $assoc_args, $_ = null, $send_to_shell = true, $interactive = false ) {
	check_proc_available( 'run_mysql_command' );

	/**
	 * @var array<resource> $descriptors
	 */
	$descriptors = ( $interactive || $send_to_shell ) ?
		[
			0 => STDIN,
			1 => STDOUT,
			2 => STDERR,
		] :
		[
			0 => STDIN,
			1 => [ 'pipe', 'w' ],
			2 => Process::stderr_descriptor(),
		];

	$stdout = '';
	$stderr = '';

	/**
	 * @var array<int, resource> $pipes
	 */
	$pipes = [];

	if ( isset( $assoc_args['host'] ) ) {
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysql_host_to_cli_args -- Misidentified as PHP native MySQL function.
		$assoc_args = array_merge( $assoc_args, mysql_host_to_cli_args( $assoc_args['host'] ) );
	}

	if ( isset( $assoc_args['pass'] ) ) {
		$old_password = getenv( 'MYSQL_PWD' );
		putenv( 'MYSQL_PWD=' . $assoc_args['pass'] );
		unset( $assoc_args['pass'] );
	}

	$final_cmd = force_env_on_nix_systems( $cmd ) . assoc_args_to_str( $assoc_args );

	WP_CLI::debug( 'Final MySQL command: ' . $final_cmd, 'db' );
	$process = proc_open_compat( $final_cmd, $descriptors, $pipes );

	if ( isset( $old_password ) ) {
		putenv( 'MYSQL_PWD=' . $old_password );
	}

	if ( ! $process ) {
		WP_CLI::debug( 'Failed to create a valid process using proc_open_compat()', 'db' );
		WP_CLI::halt( 1 );
	}

	if ( is_resource( $process ) && ! $send_to_shell && ! $interactive ) {
		list( $stdout, $stderr, $exit_code ) = Process::finish_capture( $process, $pipes, $descriptors[2] );
	} else {
		$exit_code = proc_close( $process );
	}

	if ( $exit_code && ( $send_to_shell || $interactive ) ) {
		WP_CLI::halt( $exit_code );
	}

	return [
		$stdout,
		$stderr,
		$exit_code,
	];
}

/**
 * Render PHP or other types of files using Mustache templates.
 *
 * IMPORTANT: Automatic HTML escaping is disabled!
 *
 * @param string               $template_name
 * @param array<string, mixed> $data
 * @return string
 */
function mustache_render( $template_name, $data = [] ) {
	if ( ! file_exists( $template_name ) ) {
		$template_name = WP_CLI_ROOT . "/templates/$template_name";
	}

	$template = (string) file_get_contents( $template_name );

	$mustache = new Mustache_Engine(
		[
			'escape' => function ( $val ) {
				return $val; },
		]
	);

	return $mustache->render( $template, $data );
}

/**
 * Create a progress bar to display percent completion of a given operation.
 *
 * Progress bar is written to STDOUT, and disabled when command is piped. Progress
 * advances with `$progress->tick()`, and completes with `$progress->finish()`.
 * Process bar also indicates elapsed time and expected total time.
 *
 * ```
 * # `wp user generate` ticks progress bar each time a new user is created.
 * #
 * # $ wp user generate --count=500
 * # Generating users  22 % [=======>                             ] 0:05 / 0:23
 *
 * $progress = \WP_CLI\Utils\make_progress_bar( 'Generating users', $count );
 * for ( $i = 0; $i < $count; $i++ ) {
 *     // uses wp_insert_user() to insert the user
 *     $progress->tick();
 * }
 * $progress->finish();
 * ```
 *
 * @access public
 * @category Output
 *
 * @param string  $message  Text to display before the progress bar.
 * @param integer $count    Total number of ticks to be performed.
 * @param int     $interval Optional. The interval in milliseconds between updates. Default 100.
 * @return \cli\progress\Bar|\WP_CLI\NoOp
 */
function make_progress_bar( $message, $count, $interval = 100 ) {
	if ( Shell::isPiped() ) {
		return new NoOp();
	}

	return new Bar( $message, $count, $interval );
}

/**
 * Helper function to use wp_parse_url when available or fall back to PHP's
 * parse_url if not.
 *
 * Additionally, this adds 'http://' to the URL if no scheme was found.
 *
 * @param string $url             The URL to parse.
 * @param int    $component       Optional. The specific component to retrieve.
 *                                Use one of the PHP predefined constants to
 *                                specify which one. Defaults to -1 (= return
 *                                all parts as an array).
 * @param bool   $auto_add_scheme Optional. Automatically add an http:// scheme if
 *                                none was found. Defaults to true.
 * @return mixed False on parse failure; Array of URL components on success;
 *               When a specific component has been requested: null if the
 *               component doesn't exist in the given URL; a string or - in the
 *               case of PHP_URL_PORT - integer when it does. See parse_url()'s
 *               return values.
 *
 * @phpstan-param int<-1, 7> $component
 * @phpstan-return ($component is non-negative-int ? string|null|int|false : array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, query?: string, path?: string, fragment?: string})
 */
function parse_url( $url, $component = - 1, $auto_add_scheme = true ) {
	if ( function_exists( 'wp_parse_url' ) ) {
		$url_parts = wp_parse_url( $url, $component );
	} else {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Fallback.
		$url_parts = \parse_url( $url, $component );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Own version based on WP one.
	if ( $auto_add_scheme && ! parse_url( $url, PHP_URL_SCHEME, false ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Own version based on WP one.
		$url_parts = parse_url( 'http://' . $url, $component, false );
	}

	return $url_parts;
}

/**
 * Check if we're running in a Windows environment (cmd.exe).
 *
 * @return bool
 */
function is_windows() {
	$test_is_windows = getenv( 'WP_CLI_TEST_IS_WINDOWS' );
	return false !== $test_is_windows ? (bool) $test_is_windows : strtoupper( substr( PHP_OS, 0, 3 ) ) === 'WIN';
}

/**
 * Replace magic constants in some PHP source code.
 *
 * Replaces the __FILE__ and __DIR__ magic constants with the values they are
 * supposed to represent at runtime.
 *
 * @deprecated 2.13.0 Use Path::replace_path_consts() instead.
 *
 * @param string $source The PHP code to manipulate.
 * @param string $path The path to use instead of the magic constants.
 * @return string Adapted PHP code.
 */
function replace_path_consts( $source, $path ) {
	return Path::replace_path_consts( $source, $path );
}

/**
 * Make a HTTP request to a remote URL.
 *
 * Wraps the Requests HTTP library to ensure every request includes a cert.
 *
 * ```
 * # `wp core download` verifies the hash for a downloaded WordPress archive
 *
 * $md5_response = Utils\http_request( 'GET', $download_url . '.md5' );
 * if ( 20 != substr( $md5_response->status_code, 0, 2 ) ) {
 *      WP_CLI::error( "Couldn't access md5 hash for release (HTTP code {$response->status_code})" );
 * }
 * ```
 *
 * @access public
 *
 * @param string     $method  HTTP method (GET, POST, DELETE, etc.).
 * @param string     $url     URL to make the HTTP request to.
 * @param array|null $data    Data to send either as a query string for GET/HEAD requests,
 *                            or in the body for POST requests.
 * @param array      $headers Add specific headers to the request.
 * @param array      $options {
 *     Optional. An associative array of additional request options.
 *
 *     @type bool $halt_on_error Whether or not command execution should be halted on error. Default: true
 *     @type bool|string $verify A boolean to use enable/disable SSL verification
 *                               or string absolute path to CA cert to use.
 *                               Defaults to detected CA cert bundled with the Requests library.
 *     @type bool $insecure      Whether to retry automatically without certificate validation.
 *     @type int  $max_retries   Maximum number of retries of failed requests. Default 3.
 * }
 * @param string               $method  HTTP method.
 * @param string               $url     URL to request.
 * @param array<string, mixed>|string|null $data Array of data to send or string.
 * @param array<string, string> $headers Array of headers to send.
 * @param array<string, mixed> $options Array of options for the request.
 * @return \Requests_Response|Response
 * @throws RuntimeException If the request failed.
 * @throws ExitException If the request failed and $halt_on_error is true.
 */
function http_request( $method, $url, $data = null, $headers = [], $options = [] ) {
	if ( ! isset( $options['verify'] ) ) {
		// 'curl.cainfo' enforces the CA file to use, otherwise fallback to system-wide defaults then use the embedded CA file.
		$options['verify'] = ! empty( ini_get( 'curl.cainfo' ) ) ? ini_get( 'curl.cainfo' ) : true;
	}

	RequestsLibrary::register_autoloader();

	/**
	 * Filter HTTP request options used by WP-CLI.
	 *
	 * @param array{verify: bool|string, insecure?: bool, max_retries?: int, halt_on_error?: bool} $options Request options.
	 * @param string $method HTTP method (GET, POST, etc.).
	 * @param string $url Target URL.
	 * @param array|string|null $data Request body data.
	 * @param array $headers Request headers.
	 */
	$options = WP_CLI::do_hook( 'http_request_options', $options, $method, $url, $data, $headers );

	$insecure      = isset( $options['insecure'] ) && (bool) $options['insecure'];
	$halt_on_error = ! isset( $options['halt_on_error'] ) || (bool) $options['halt_on_error'];
	$max_retries   = isset( $options['max_retries'] ) && is_numeric( $options['max_retries'] ) ? (int) $options['max_retries'] : 3;
	unset( $options['halt_on_error'] );

	/**
	 * @var callable $request_method
	 */
	$request_method = [ RequestsLibrary::get_class_name(), 'request' ];

	$get_curl_errno = static function ( $exception ) {
		$curl_handle = $exception->getData();
		if ( function_exists( 'curl_errno' ) && ( is_resource( $curl_handle ) || ( is_object( $curl_handle ) && $curl_handle instanceof \CurlHandle ) ) ) {
			// @phpstan-ignore argument.type
			return curl_errno( $curl_handle );
		}

		return null;
	};

	// CURLE_COULDNT_RESOLVE_HOST = 6, CURLE_COULDNT_CONNECT = 7, CURLE_PARTIAL_FILE = 18
	// CURLE_OPERATION_TIMEDOUT = 28, CURLE_GOT_NOTHING = 52, CURLE_SEND_ERROR = 55, CURLE_RECV_ERROR = 56
	$transient_errnos = [ 6, 7, 18, 28, 52, 55, 56 ];

	// CURLE_SSL_CONNECT_ERROR = 35, CURLE_PEER_FAILED_VERIFICATION (legacy) = 51,
	// CURLE_SSL_CERTPROBLEM = 58, CURLE_SSL_CACERT / CURLE_PEER_FAILED_VERIFICATION = 60,
	// CURLE_SSL_CACERT_BADFILE = 77, CURLE_SSL_INVALIDCERTSTATUS = 91
	$ssl_errnos = [ 35, 51, 58, 60, 77, 91 ];

	$attempt           = 0;
	$last_exception    = null;
	$retry_after_delay = 1; // Start with 1 second delay.

	while ( $attempt < $max_retries ) {
		++$attempt;
		try {
			try {
				return $request_method( $url, $headers, $data, $method, $options );
			} catch ( \Requests_Exception | \WpOrg\Requests\Exception $exception ) {
				$curl_errno = $get_curl_errno( $exception );
				// CURLE_SSL_CACERT = 60
				$is_ssl_cacert_error = null !== $curl_errno && 60 === $curl_errno;

				if (
					true !== $options['verify']
					|| 'curlerror' !== $exception->getType()
					|| ! $is_ssl_cacert_error
				) {
					throw $exception;
				}

				$options['verify'] = get_default_cacert( $halt_on_error );

				return $request_method( $url, $headers, $data, $method, $options );
			}
		} catch ( \Requests_Exception | \WpOrg\Requests\Exception $exception ) {
			$curl_errno         = $get_curl_errno( $exception );
			$is_ssl_error       = null !== $curl_errno && in_array( $curl_errno, $ssl_errnos, true );
			$is_transient_error = null !== $curl_errno && in_array( $curl_errno, $transient_errnos, true );

			if (
				! $insecure
				||
				'curlerror' !== $exception->getType()
				||
				! $is_ssl_error
			) {
				// Check if this is a transient error that should be retried.
				if ( ! $is_transient_error || $attempt >= $max_retries ) {
					$error_msg = sprintf( "Failed to get url '%s': %s.", $url, $exception->getMessage() );
					if ( $halt_on_error ) {
						WP_CLI::error( $error_msg );
					}
					throw new RuntimeException( $error_msg, 0, $exception );
				}

				// Store exception and retry.
				$last_exception = $exception;
				WP_CLI::debug( sprintf( 'Retrying HTTP request to %s (retry %d/%d) after transient error: %s', $url, $attempt, $max_retries, $exception->getMessage() ), 'http' );
				sleep( $retry_after_delay );
				$retry_after_delay = min( $retry_after_delay * 2, 10 ); // Exponential backoff, max 10 seconds.
				continue;
			}

			$warning = sprintf(
				"Re-trying without verify after failing to get verified url '%s' %s.",
				$url,
				$exception->getMessage()
			);
			WP_CLI::warning( $warning );

			// Disable certificate validation for the next try.
			$options['verify'] = false;

			try {
				return $request_method( $url, $headers, $data, $method, $options );
			} catch ( \Requests_Exception | \WpOrg\Requests\Exception $retry_exception ) {
				// Check if this is a transient error that should be retried.
				$retry_curl_errno   = $get_curl_errno( $retry_exception );
				$is_retry_transient = null !== $retry_curl_errno && in_array( $retry_curl_errno, $transient_errnos, true );

				if ( $is_retry_transient && $attempt < $max_retries ) {
					// Transient error, let the retry loop handle it.
					$last_exception = $retry_exception;
					WP_CLI::debug( sprintf( 'Retrying HTTP request to %s (retry %d/%d) after transient error: %s', $url, $attempt, $max_retries, $retry_exception->getMessage() ), 'http' );
					sleep( $retry_after_delay );
					$retry_after_delay = min( $retry_after_delay * 2, 10 ); // Exponential backoff, max 10 seconds.
					continue;
				}

				$error_msg = sprintf( "Failed to get non-verified url '%s' %s.", $url, $retry_exception->getMessage() );
				if ( $halt_on_error ) {
					WP_CLI::error( $error_msg );
				}
				throw new RuntimeException( $error_msg, 0, $retry_exception );
			}
		}
	}

	// All retries exhausted, throw the last exception.
	$error_msg = sprintf( "Failed to get url '%s' after %d attempts.", $url, $max_retries );
	if ( $halt_on_error ) {
		WP_CLI::error( $error_msg );
	}
	throw new RuntimeException( $error_msg, 0, $last_exception );
}

/**
 * Gets the full path to the default CA cert.
 *
 * @param bool $halt_on_error Whether or not command execution should be halted on error. Default: false
 * @return string Absolute path to the default CA cert.
 * @throws RuntimeException If unable to locate the cert.
 * @throws ExitException If unable to locate the cert and $halt_on_error is true.
 */
function get_default_cacert( $halt_on_error = false ) {
	$cert_path = RequestsLibrary::get_bundled_certificate_path();
	$error_msg = 'Cannot find SSL certificate.';

	if ( Path::inside_phar( $cert_path ) ) {
		// cURL can't read Phar archives.
		return extract_from_phar( $cert_path );
	}

	if ( file_exists( $cert_path ) ) {
		return $cert_path;
	}

	if ( $halt_on_error ) {
		WP_CLI::error( $error_msg );
	}

	throw new RuntimeException( $error_msg );
}

/**
 * Increments a version string using the "x.y.z-pre" format.
 *
 * Can increment the major, minor or patch number by one.
 * If $new_version == "same" the version string is not changed.
 * If $new_version is not a known keyword, it will be used as the new version string directly.
 *
 * @param string $current_version
 * @param string $new_version
 * @return string
 */
function increment_version( $current_version, $new_version ) {
	// split version assuming the format is x.y.z-pre.
	$_current_version    = explode( '-', $current_version, 2 );
	$_current_version[0] = explode( '.', $_current_version[0] );

	$_current_version = array_slice( $_current_version, 0, 2 );

	/**
	 * @var array{0: list<string>, 1?: string|list<string>|null} $_current_version
	 */
	// @phpstan-ignore varTag.type
	switch ( $new_version ) {
		case 'same':
			// do nothing.
			break;

		case 'patch':
			$_current_version[0][2] = (int) $_current_version[0][2] + 1;

			$_current_version = [ $_current_version[0] ]; // Drop possible pre-release info.
			break;

		case 'minor':
			$_current_version[0][1] = (int) $_current_version[0][1] + 1;
			$_current_version[0][2] = 0;

			$_current_version = [ $_current_version[0] ]; // Drop possible pre-release info.
			break;

		case 'major':
			$_current_version[0][0] = (int) $_current_version[0][0] + 1;
			$_current_version[0][1] = 0;
			$_current_version[0][2] = 0;

			$_current_version = [ $_current_version[0] ]; // Drop possible pre-release info.
			break;

		default: // not a keyword.
			$_current_version = [ [ $new_version ] ];
			break;
	}

	// Reconstruct version string.
	$_current_version[0] = implode( '.', $_current_version[0] );
	// @phpstan-ignore argument.type
	$_current_version = implode( '-', $_current_version );

	return $_current_version;
}

/**
 * Compare two version strings to get the named semantic version.
 *
 * @access public
 *
 * @param string $new_version
 * @param string $original_version
 * @return string 'major', 'minor', 'patch'
 */
function get_named_sem_ver( $new_version, $original_version ) {

	if ( ! Comparator::greaterThan( $new_version, $original_version ) ) {
		return '';
	}

	$parts = explode( '-', $original_version );
	$bits  = explode( '.', $parts[0] );
	$major = $bits[0];
	if ( isset( $bits[1] ) ) {
		$minor = $bits[1];
	}

	try {
		if ( isset( $minor ) && Semver::satisfies( $new_version, "{$major}.{$minor}.x" ) ) {
			return 'patch';
		}

		if ( Semver::satisfies( $new_version, "{$major}.x.x" ) ) {
			return 'minor';
		}
	} catch ( \UnexpectedValueException $e ) {
		return '';
	}

	return 'major';
}

/**
 * Return the flag value or, if it's not set, the $default value.
 *
 * Because flags can be negated (e.g. --no-quiet to negate --quiet), this
 * function provides a safer alternative to using
 * `isset( $assoc_args['quiet'] )` or similar.
 *
 * @access public
 * @category Input
 *
 * @param array<string|int, mixed> $assoc_args Arguments array.
 * @param string|int               $flag       Flag to get the value.
 * @param mixed                    $default    Default value for the flag. Default: NULL.
 * @return mixed
 */
function get_flag_value( $assoc_args, $flag, $default = null ) {
	return isset( $assoc_args[ $flag ] ) ? $assoc_args[ $flag ] : $default;
}

/**
 * Get the home directory.
 *
 * @deprecated 2.13.0 Use Path::get_home_dir() instead.
 *
 * @access public
 * @category System
 *
 * @return string
 */
function get_home_dir() {
	return Path::get_home_dir();
}

/**
 * Appends a trailing slash.
 *
 * @deprecated 2.13.0 Use Path::trailingslashit() instead.
 *
 * @access public
 * @category System
 *
 * @param string $string What to add the trailing slash to.
 * @return string String with trailing slash added.
 */
function trailingslashit( $string ) {
	return Path::trailingslashit( $string );
}

/**
 * Check if a path is a PHP stream URL.
 *
 * @deprecated 2.13.0 Use Path::is_stream() instead.
 *
 * @access public
 * @category System
 *
 * @param string $path The resource path or URL.
 * @return bool True if the path is a PHP stream URL, false otherwise.
 */
function is_stream( $path ) {
	return Path::is_stream( $path );
}

/**
 * Normalize a filesystem path.
 *
 * On Windows systems, replaces backslashes with forward slashes
 * and forces upper-case drive letters.
 * Allows for two leading slashes for Windows network shares, but
 * ensures that all other duplicate slashes are reduced to a single one.
 * Ensures upper-case drive letters on Windows systems.
 * Allows for PHP file wrappers.
 *
 * @deprecated 2.13.0 Use Path::normalize() instead.
 *
 * @access public
 * @category System
 *
 * @param string $path Path to normalize.
 * @return string Normalized path.
 */
function normalize_path( $path ) {
	return Path::normalize( $path );
}


/**
 * Convert Windows EOLs to *nix.
 *
 * @param string $str String to convert.
 * @return string String with carriage return / newline pairs reduced to newlines.
 */
function normalize_eols( $str ) {
	return str_replace( "\r\n", "\n", $str );
}

/**
 * Get the system's temp directory. Warns user if it isn't writable.
 *
 * @access public
 * @category System
 *
 * @return string
 */
function get_temp_dir() {
	static $temp = '';

	if ( $temp ) {
		return $temp;
	}

	// `sys_get_temp_dir()` introduced PHP 5.2.1. Will always return something.
	$temp = Path::trailingslashit( sys_get_temp_dir() );

	if ( ! is_writable( $temp ) ) {
		WP_CLI::warning( "Temp directory isn't writable: {$temp}" );
	}

	return $temp;
}

/**
 * Create a unique temporary file safely without following symlinks.
 *
 * The file is only readable and writable by its owner on non-Windows systems.
 *
 * The file is created in the directory returned by WP-CLI's `get_temp_dir()`
 * (based on `sys_get_temp_dir()`), not WordPress's `get_temp_dir()`, and is
 * not removed automatically; callers are responsible for cleaning it up.
 *
 * On failure, this function exits via `WP_CLI::error()` rather than throwing.
 *
 * @access public
 * @category System
 *
 * @param string $prefix Optional. Prefix for the temporary file name. Default 'wp-cli-'.
 * @param string $suffix Optional. Suffix for the temporary file name. Default ''.
 * @return string Path to the created temporary file.
 */
function make_temp_file( $prefix = 'wp-cli-', $suffix = '' ) {
	if ( false !== strpbrk( $prefix, "/\\\0" ) || false !== strpbrk( $suffix, "/\\\0" ) ) {
		WP_CLI::error( 'Invalid temporary file prefix or suffix.' );
	}

	$temp_dir = get_temp_dir();
	$attempts = 0;

	do {
		$path = $temp_dir . uniqid( $prefix, true ) . $suffix;

		// Restrict the file to its owner, as callers may write sensitive data to it.
		$old_umask = umask( 0177 );
		$handle    = @fopen( $path, 'xb' );
		umask( $old_umask );

		++$attempts;
	} while ( ! $handle && $attempts < 100 );

	if ( ! $handle ) {
		WP_CLI::error( 'Failed to create a temporary file.' );
	}

	fclose( $handle );

	return $path;
}

/**
 * Create a unique temporary directory safely without following symlinks.
 *
 * The directory is only accessible by its owner on non-Windows systems.
 *
 * The directory is created in the directory returned by WP-CLI's `get_temp_dir()`
 * (based on `sys_get_temp_dir()`), not WordPress's `get_temp_dir()`, and is
 * not removed automatically; callers are responsible for cleaning it up.
 *
 * On failure, this function exits via `WP_CLI::error()` rather than throwing.
 *
 * @access public
 * @category System
 *
 * @param string $prefix Optional. Prefix for the temporary directory name. Default 'wp-cli-'.
 * @return string Path to the created temporary directory with a trailing slash.
 */
function make_temp_dir( $prefix = 'wp-cli-' ) {
	if ( false !== strpbrk( $prefix, "/\\\0" ) ) {
		WP_CLI::error( 'Invalid temporary directory prefix.' );
	}

	$temp_dir = get_temp_dir();
	$attempts = 0;

	do {
		$path    = $temp_dir . uniqid( $prefix, true );
		$success = @mkdir( $path, 0700 );
		++$attempts;
	} while ( ! $success && $attempts < 100 );

	if ( ! $success ) {
		WP_CLI::error( 'Failed to create a temporary directory.' );
	}

	return Path::trailingslashit( $path );
}

/**
 * Parse a SSH url for its host, port, and path.
 *
 * Similar to parse_url(), but adds support for defined SSH aliases.
 *
 * ```
 * host OR host/path/to/wordpress OR host:port/path/to/wordpress
 * ```
 *
 * @access public
 *
 * @param string $url
 * @param int $component
 * @return mixed
 *
 * @phpstan-return ($component is non-negative-int ? string|null : array{scheme?: string, user?: string, host?: string, port?: string, path?: string})
 */
function parse_ssh_url( $url, $component = -1 ) {
	preg_match( '#^((docker|docker\-compose|docker\-compose\-run|ssh|vagrant):)?(([^@:]+)@)?([^:/~]+)(:([\d]*))?((/|~)(.+))?$#', $url, $matches );
	/**
	 * @var array{scheme?: string, user?: string, host?: string, port?: string, path?: string} $bits
	 */
	$bits = [];
	foreach ( [
		2 => 'scheme',
		4 => 'user',
		5 => 'host',
		7 => 'port',
		8 => 'path',
	] as $i => $key ) {
		if ( ! empty( $matches[ $i ] ) ) {
			$bits[ $key ] = $matches[ $i ];
		}
	}

	// Find the hostname from `vagrant ssh-config` automatically.
	if ( preg_match( '/^vagrant:?/', $url ) ) {
		if ( isset( $bits['host'] ) && 'vagrant' === $bits['host'] && empty( $bits['scheme'] ) ) {
			$bits['scheme'] = 'vagrant';
			$bits['host']   = '';
		}
	}

	switch ( $component ) {
		case PHP_URL_SCHEME:
			return isset( $bits['scheme'] ) ? $bits['scheme'] : null;
		case PHP_URL_USER:
			return isset( $bits['user'] ) ? $bits['user'] : null;
		case PHP_URL_HOST:
			return isset( $bits['host'] ) ? $bits['host'] : null;
		case PHP_URL_PATH:
			return isset( $bits['path'] ) ? $bits['path'] : null;
		case PHP_URL_PORT:
			return isset( $bits['port'] ) ? $bits['port'] : null;
		default:
			return $bits;
	}
}

/**
 * Report the results of the same operation against multiple resources.
 *
 * @access public
 * @category Input
 *
 * @param string       $noun      Resource being affected (e.g. plugin).
 * @param string       $verb      Type of action happening to the noun (e.g. activate).
 * @param integer      $total     Total number of resource being affected.
 * @param integer      $successes Number of successful operations.
 * @param integer      $failures  Number of failures.
 * @param null|integer $skips     Optional. Number of skipped operations. Default null (don't show skips).
 * @return void
 */
function report_batch_operation_results( $noun, $verb, $total, $successes, $failures, $skips = null ) {
	$plural_noun           = $noun . 's';
	$past_tense_verb       = past_tense_verb( $verb );
	$past_tense_verb_upper = ucfirst( $past_tense_verb );
	if ( $failures ) {
		$failed_skipped_message = null === $skips ? '' : " ({$failures} failed" . ( $skips ? ", {$skips} skipped" : '' ) . ')';
		if ( $successes ) {
			WP_CLI::error( "Only {$past_tense_verb} {$successes} of {$total} {$plural_noun}{$failed_skipped_message}." );
		} else {
			WP_CLI::error( "No {$plural_noun} {$past_tense_verb}{$failed_skipped_message}." );
		}
	} else {
		$skipped_message = $skips ? " ({$skips} skipped)" : '';
		if ( $successes || $skips ) {
			WP_CLI::success( "{$past_tense_verb_upper} {$successes} of {$total} {$plural_noun}{$skipped_message}." );
		} else {
			$message = $total > 1 ? ucfirst( $plural_noun ) : ucfirst( $noun );
			WP_CLI::success( "{$message} already {$past_tense_verb}." );
		}
	}
}

/**
 * Parse a string of command line arguments into an $argv-esqe variable.
 *
 * @access public
 * @category Input
 *
 * @param string $arguments
 * @return array<string>
 */
function parse_str_to_argv( $arguments ) {
	preg_match_all( '/(?:--[^\s=]+=(["\'])((\\{2})*|[^\\\\](?:\\{2})*|(?:[^\1]+?[^\\\\](\\{2})*))\1|--[^\s=]+=[^\s]+|--[^\s=]+|(["\'])((\\{2})*|[^\\\\](?:\\{2})*|(?:[^\5]+?[^\\\\](\\{2})*))\5|[^\s]+)/', $arguments, $matches, PREG_SET_ORDER );
	$argv = [];
	foreach ( $matches as $match ) {
		// Check if this is a quoted associative argument (--key="value" or --key='value').
		// For associative args, groups 1 and 2 contain the quote char and value.
		// For positional args, groups 5 and 6 contain the quote char and value, and group 1 is empty.
		if ( isset( $match[1], $match[2] ) && 0 < strlen( $match[1] ) ) {
			// Extract the key part (everything before the quote).
			if ( preg_match( '/^(--[^=]+=)/', $match[0], $key_match ) ) {
				$value = $match[2];
				// Unescape the quote character that was used to wrap the value.
				$quote_char = $match[1];
				$value      = str_replace( '\\' . $quote_char, $quote_char, $value );
				// Reconstruct without the outer quotes.
				$argv[] = $key_match[1] . $value;
			} else {
				$argv[] = $match[0];
			}
		} elseif ( isset( $match[5], $match[6] ) ) {
			// This is a quoted positional argument.
			$value = $match[6];
			// Unescape the quote character that was used to wrap the value.
			$quote_char = $match[5];
			$value      = str_replace( '\\' . $quote_char, $quote_char, $value );
			$argv[]     = $value;
		} else {
			// Unquoted argument.
			$argv[] = $match[0];
		}
	}
	return $argv;
}

/**
 * Locale-independent version of basename()
 *
 * @deprecated 2.13.0 Use Path::basename() instead.
 *
 * @access public
 *
 * @param string $path
 * @param string $suffix
 * @return string
 */
function basename( $path, $suffix = '' ) {
	return Path::basename( $path, $suffix );
}

/**
 * Checks whether the output of the current script is a TTY or a pipe / redirect
 *
 * Returns `true` if `STDOUT` output is being redirected to a pipe or a file; `false` is
 * output is being sent directly to the terminal.
 *
 * If an env variable `SHELL_PIPE` exists, the returned result depends on its
 * value. Strings like `1`, `0`, `yes`, `no`, that validate to booleans are accepted.
 *
 * To enable ASCII formatting even when the shell is piped, use the
 * ENV variable `SHELL_PIPE=0`.
 * ```
 * SHELL_PIPE=0 wp plugin list | cat
 * ```
 *
 * Note that the db command forwards to the mysql client, which is unaware of the env
 * variable. For db commands, pass the `--table` option instead.
 * ```
 * wp db query --table "SELECT 1" | cat
 * ```
 *
 * @access public
 *
 * @return bool
 */
function isPiped() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- Renaming would break BC.
	$shell_pipe = getenv( 'SHELL_PIPE' );

	if ( false !== $shell_pipe ) {
		return filter_var( $shell_pipe, FILTER_VALIDATE_BOOLEAN );
	}

	return function_exists( 'posix_isatty' ) && ! posix_isatty( STDOUT );
}

/**
 * Check whether the current command is running interactively.
 *
 * Both input and output need to be attached to a terminal: without a
 * terminal on STDIN there is nobody to answer a prompt, and without one
 * on STDOUT the prompt itself would end up in a pipe or file instead of in
 * front of the user.
 *
 * @access public
 *
 * @return bool
 */
function is_interactive() {
	// A truthy SHELL_PIPE environment variable forces non-interactive mode.
	// A falsy one only opts out of the pipe detection, it cannot declare a
	// session interactive: the terminal checks below still have to pass.
	if ( isPiped() ) {
		return false;
	}

	return defined( 'STDIN' ) && defined( 'STDOUT' ) && stream_isatty( STDIN ) && stream_isatty( STDOUT );
}

/**
 * Expand within paths to their matching paths.
 *
 * Has no effect on paths which do not use glob patterns.
 *
 * @param string|array<string>  $paths Single path as a string, or an array of paths.
 * @param int|'default'         $flags Optional. Flags to pass to glob. Defaults to GLOB_BRACE.
 * @return array<string> Expanded paths.
 */
function expand_globs( $paths, $flags = 'default' ) {
	// Compatibility for systems without GLOB_BRACE.
	$glob_func = 'glob';
	if ( 'default' === $flags ) {
		if ( ! defined( 'GLOB_BRACE' ) || getenv( 'WP_CLI_TEST_EXPAND_GLOBS_NO_GLOB_BRACE' ) ) {
			$glob_func = 'WP_CLI\Utils\glob_brace';
		} else {
			$flags = GLOB_BRACE;
		}
	}

	$expanded = [];

	foreach ( (array) $paths as $path ) {
		$matching = [ $path ];

		if ( preg_match( '/[' . preg_quote( '*?[]{}!', '/' ) . ']/', $path ) ) {
			/**
			 * @var int $flags
			 */
			$matching = $glob_func( $path, $flags ) ?: [];
		}
		$expanded = array_merge( $expanded, $matching );
	}

	return array_values( array_unique( $expanded ) );
}

/**
 * Simulate a `glob()` with the `GLOB_BRACE` flag set. For systems (eg Alpine Linux) built against a libc library (eg https://www.musl-libc.org/) that lacks it.
 * Copied and adapted from Zend Framework's `Glob::fallbackGlob()` and Glob::nextBraceSub()`.
 *
 * Zend Framework (https://framework.zend.com/)
 *
 * @link      https://github.com/zendframework/zf2 for the canonical source repository
 * @copyright Copyright (c) 2005-2015 Zend Technologies USA Inc. (https://www.zend.com)
 * @license   https://framework.zend.com/license/new-bsd New BSD License
 *
 * @param string             $pattern     Filename pattern.
 * @param int|'default'|null $dummy_flags Ignored. Accepts the flags argument from expand_globs().
 * @return array<string> Array of paths.
 */
function glob_brace( $pattern, $dummy_flags = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $dummy_flags is needed for compatibility with the libc implementation.

	static $next_brace_sub;
	if ( ! $next_brace_sub ) {
		// Find the end of the subpattern in a brace expression.
		$next_brace_sub = function ( $pattern, $current ) {
			$length = strlen( $pattern );
			$depth  = 0;

			while ( $current < $length ) {
				if ( '\\' === $pattern[ $current ] ) {
					if ( ++$current === $length ) {
						break;
					}
					++$current;
				} else {
					if ( ( '}' === $pattern[ $current ] && 0 === $depth-- ) || ( ',' === $pattern[ $current ] && 0 === $depth ) ) {
						break;
					}

					if ( '{' === $pattern[ $current++ ] ) {
						++$depth;
					}
				}
			}

			return $current < $length ? $current : null;
		};
	}

	$length = strlen( $pattern );

	// Find first opening brace.
	$begin = 0;
	while ( $begin < $length ) {
		if ( '\\' === $pattern[ $begin ] ) {
			++$begin;
		} elseif ( '{' === $pattern[ $begin ] ) {
			break;
		}
		++$begin;
	}

	// Find comma or matching closing brace.
	$next = $next_brace_sub( $pattern, $begin + 1 );
	if ( null === $next ) {
		$result = glob( $pattern );
		return $result ?: [];
	}

	$rest = $next;

	// Point `$rest` to matching closing brace.
	while ( '}' !== $pattern[ $rest ] ) {
		$rest = $next_brace_sub( $pattern, $rest + 1 );
		if ( null === $rest ) {
			$result = glob( $pattern );
			return $result ?: [];
		}
	}

	$paths = [];
	$p     = $begin + 1;

	// For each comma-separated subpattern.
	do {
		$subpattern = substr( $pattern, 0, $begin )
			. substr( $pattern, $p, $next - $p )
			. substr( $pattern, $rest + 1 );

		$result = glob_brace( $subpattern );
		if ( ! empty( $result ) ) {
			$paths = array_merge( $paths, $result );
		}

		if ( '}' === $pattern[ $next ] ) {
			break;
		}

		$p    = $next + 1;
		$next = $next_brace_sub( $pattern, $p );
	} while ( null !== $next );

	return array_values( array_unique( $paths ) );
}

/**
 * Get the closest suggestion for a mistyped target term amongst a list of
 * options.
 *
 * Uses the Levenshtein algorithm to calculate the relative "distance" between
 * terms.
 *
 * If the "distance" to the closest term is higher than the threshold, an empty
 * string is returned.
 *
 * The built-in alias map below is command vocabulary ('add' => 'create' and
 * friends) and is applied before, and independently of, the threshold. Callers
 * matching something other than command names - parameter names, for instance -
 * should pass false for $use_aliases so that only the distance decides.
 *
 * @param string        $target      Target term to get a suggestion for.
 * @param array<string> $options     Array with possible options.
 * @param int           $threshold   Threshold above which to return an empty string.
 * @param bool          $use_aliases Whether to consult the built-in command alias map.
 * @return string
 */
function get_suggestion( $target, array $options, $threshold = 2, $use_aliases = true ) {

	$suggestion_map = [
		'add'        => 'create',
		'check'      => 'check-update',
		'capability' => 'cap',
		'clear'      => 'flush',
		'decrement'  => 'decr',
		'del'        => 'delete',
		'directory'  => 'dir',
		'exec'       => 'eval',
		'exec-file'  => 'eval-file',
		'increment'  => 'incr',
		'language'   => 'locale',
		'lang'       => 'locale',
		'new'        => 'create',
		'number'     => 'count',
		'remove'     => 'delete',
		'regen'      => 'regenerate',
		'rep'        => 'replace',
		'repl'       => 'replace',
		'trash'      => 'delete',
		'v'          => 'version',
	];

	if ( $use_aliases
		&& array_key_exists( $target, $suggestion_map )
		&& in_array( $suggestion_map[ $target ], $options, true )
	) {
		return $suggestion_map[ $target ];
	}

	if ( empty( $options ) ) {
		return '';
	}

	$levenshtein = [];

	foreach ( $options as $option ) {
		$distance               = levenshtein( $option, $target );
		$levenshtein[ $option ] = $distance;
	}

	// Sort known command strings by distance to user entry.
	asort( $levenshtein );

	// Fetch the closest command string.
	reset( $levenshtein );
	$suggestion = key( $levenshtein );

	// Only return a suggestion if below a given threshold.
	return $levenshtein[ $suggestion ] <= $threshold && $suggestion !== $target
		? (string) $suggestion
		: '';
}

/**
 * Get a Phar-safe version of a path.
 *
 * For paths inside a Phar, this strips the outer filesystem's location to
 * reduce the path to what it needs to be within the Phar archive.
 *
 * Use the __FILE__ or __DIR__ constants as a starting point.
 *
 * @deprecated 2.13.0 Use Path::phar_safe() instead.
 *
 * @param string $path An absolute path that might be within a Phar.
 * @return string A Phar-safe version of the path.
 */
function phar_safe_path( $path ) {
	return Path::phar_safe( $path );
}

/**
 * Maybe prefix command string with "/usr/bin/env".
 * Removes (if there) if Windows, adds (if not there) if not.
 *
 * @param string $command
 * @return string
 */
function force_env_on_nix_systems( $command ) {
	$env_prefix     = '/usr/bin/env ';
	$env_prefix_len = strlen( $env_prefix );
	if ( is_windows() ) {
		if ( 0 === strncmp( $command, $env_prefix, $env_prefix_len ) ) {
			$command = substr( $command, $env_prefix_len );
		}
	} elseif ( 0 !== strncmp( $command, $env_prefix, $env_prefix_len ) ) {
		$command = $env_prefix . $command;
	}
	return $command;
}

/**
 * Check that `proc_open()` and `proc_close()` haven't been disabled.
 *
 * @param string $context Optional. If set will appear in error message. Default null.
 * @param bool   $return  Optional. If set will return false rather than error out. Default false.
 * @return bool
 */
function check_proc_available( $context = null, $return = false ) {
	if ( ! function_exists( 'proc_open' ) || ! function_exists( 'proc_close' ) ) {
		if ( $return ) {
			return false;
		}
		$msg = 'The PHP functions `proc_open()` and/or `proc_close()` are disabled. Please check your PHP ini directive `disable_functions` or suhosin settings.';
		if ( $context ) {
			WP_CLI::error( sprintf( "Cannot do '%s': %s", $context, $msg ) );
		} else {
			WP_CLI::error( $msg );
		}
	}
	return true;
}

/**
 * Returns past tense of verb, with limited accuracy. Only regular verbs catered for, apart from "reset".
 *
 * @param string $verb Verb to return past tense of.
 * @return string
 */
function past_tense_verb( $verb ) {
	static $irregular = [
		'reset' => 'reset',
	];
	if ( isset( $irregular[ $verb ] ) ) {
		return $irregular[ $verb ];
	}
	$last = substr( $verb, -1 );
	if ( 'e' === $last ) {
		$verb = substr( $verb, 0, -1 );
	} elseif ( 'y' === $last && ! preg_match( '/[aeiou]y$/', $verb ) ) {
		$verb = substr( $verb, 0, -1 ) . 'i';
	} elseif ( preg_match( '/^(un)?[^aeiou]*[aeiou][^aeiouhwxy]$/', $verb ) ) {
		// Rule of thumb that most (all?) one-voweled regular verbs ending in vowel + consonant (excluding "h", "w", "x", "y") double their final consonant - misses many cases (eg "submit").
		// Also applies to such verbs prefixed with "un" (eg "unspam" => "unspammed").
		$verb .= $last;
	}
	return $verb . 'ed';
}

/**
 * Get the path to the PHP binary used when executing WP-CLI.
 *
 * Environment values permit specific binaries to be indicated.
 *
 * @access public
 * @category System
 *
 * @return string
 */
function get_php_binary() {
	// Phar installs always use PHP_BINARY.
	if ( Path::inside_phar() ) {
		return PHP_BINARY;
	}

	$wp_cli_php_used = getenv( 'WP_CLI_PHP_USED' );
	if ( false !== $wp_cli_php_used ) {
		return $wp_cli_php_used;
	}

	$wp_cli_php = getenv( 'WP_CLI_PHP' );
	if ( false !== $wp_cli_php ) {
		return $wp_cli_php;
	}

	return PHP_BINARY;
}

/**
 * Windows compatible `proc_open()`.
 * Works around bug in PHP, and also deals with *nix-like `ENV_VAR=blah cmd` environment variable prefixes.
 *
 * @access public
 *
 * @param string                            $cmd            Command to execute.
 * @param array<int, list<string>|resource> $descriptorspec Indexed array of descriptor numbers and their values.
 * @param array<int, resource>              &$pipes         Indexed array of file pointers that correspond to PHP's end of any pipes that are created.
 * @param string|null                       $cwd            Initial working directory for the command. Defaults to the current one.
 * @param array<string, string>|null        $env            Array of environment variables.
 * @param array<string, bool>|null          $other_options  Array of additional options (Windows only).
 * @return resource|false Command stripped of any environment variable settings, or false on failure.
 *
 * @param-out array<int, resource> $pipes
 */
function proc_open_compat( $cmd, $descriptorspec, &$pipes, $cwd = null, $env = null, $other_options = null ) {
	// In thread-safe builds of PHP, chdir() only changes the working directory PHP keeps for the
	// thread, and a process started without one would start in the directory PHP was started in.
	// Pass that directory on, unless the process could not enter it, as starting it would then fail.
	if ( null === $cwd && PHP_ZTS && ! is_windows() ) {
		$current = getcwd();
		if ( false !== $current && is_executable( $current ) ) {
			$cwd = $current;
		}
	}

	// Passing STDOUT or STDERR directly makes PHP's proc_open() cast the stream to a file
	// descriptor via php_stream_cast(), which seeks the underlying fd back to PHP's cached
	// stream->position (SEEK_SET). When output is redirected to a regular file (including
	// Process::run() on Windows, where 'a' mode only seeks to EOF once on open), bytes
	// written outside that stream (via echo or an earlier child process) are not tracked
	// in stream->position and get overwritten. Flushing and omitting the descriptor lets
	// the child inherit fd 1 / fd 2 directly at its current OS offset.
	if ( defined( 'STDOUT' ) && isset( $descriptorspec[1] ) && STDOUT === $descriptorspec[1] && is_resource( STDOUT ) ) {
		fflush( STDOUT );
		unset( $descriptorspec[1] );
	}
	if ( defined( 'STDERR' ) && isset( $descriptorspec[2] ) && STDERR === $descriptorspec[2] && is_resource( STDERR ) ) {
		fflush( STDERR );
		unset( $descriptorspec[2] );
	}

	if ( is_windows() ) {
		// proc_open() inherits the current environment only when given null, whereas [] clears it.
		$inherit = ( null === $env );

		// @phpstan-ignore no.private.function
		$cmd = _proc_open_compat_win_env( $cmd, $env );

		if ( is_array( $env ) ) {
			// The variables set in front of the command add to the environment it would get otherwise,
			// as they do in a POSIX shell.
			if ( $inherit ) {
				$env = array_merge( getenv(), $env );
			}

			// Windows processes cannot do much without SystemRoot, PHP for one fails to start up.
			$system_root = getenv( 'SystemRoot' );
			if ( false !== $system_root && ! isset( array_change_key_case( $env, CASE_UPPER )['SYSTEMROOT'] ) ) {
				$env['SystemRoot'] = $system_root;
			}
		}

		// Normalize forward slashes in the executable name for Windows cmd.exe
		if ( false !== strpos( $cmd, '/' ) ) {
			if ( preg_match( '/^("[^"]*"|[^ ]+)/', $cmd, $matches ) ) {
				$executable = $matches[0];
				$rest       = substr( $cmd, strlen( $executable ) );
				$executable = str_replace( '/', '\\', $executable );
				$cmd        = $executable . $rest;
			}
		}
	}
	return proc_open( $cmd, $descriptorspec, $pipes, $cwd, $env, $other_options );
}

/**
 * For use by `proc_open_compat()` only. Separated out for ease of testing. Windows only.
 * Turns *nix-like `ENV_VAR=blah command` environment variable prefixes into stripped `cmd` with prefixed environment variables added to passed in environment array.
 *
 * @access private
 *
 * @param string                $cmd  Command to execute.
 * @param array<string, string>|null &$env Array of existing environment variables. Will be modified if any settings in command.
 * @return string Command stripped of any environment variable settings.
 */
function _proc_open_compat_win_env( $cmd, &$env ) {
	if ( false !== strpos( $cmd, '=' ) ) {
		while ( preg_match( '/^([A-Za-z_][A-Za-z0-9_]*)=(?|"([^"]*)"|\'([^\']*)\'|([^ ]*)) /', $cmd, $matches ) ) {
			$cmd = substr( $cmd, strlen( $matches[0] ) );
			if ( null === $env ) {
				$env = [];
			}
			$env[ $matches[1] ] = $matches[2];
		}
	}
	return $cmd;
}

/**
 * First half of escaping for LIKE special characters % and _ before preparing for MySQL.
 *
 * Use this only before wpdb::prepare() or esc_sql().  Reversing the order is very bad for security.
 *
 * Copied from core "wp-includes/wp-db.php". Avoids dependency on WP 4.4 wpdb.
 *
 * @access public
 *
 * @param string $text The raw text to be escaped. The input typed by the user should have no
 *                     extra or deleted slashes.
 * @return string Text in the form of a LIKE phrase. The output is not SQL safe. Call $wpdb::prepare()
 *                or real_escape next.
 */
function esc_like( $text ) {
	/**
	 * @var null|\wpdb $wpdb
	 */
	global $wpdb;

	// Check if the esc_like() method exists on the global $wpdb object.
	// We need to do this because to ensure compatibility layers like the
	// SQLite integration plugin still work.
	if ( null !== $wpdb && method_exists( $wpdb, 'esc_like' ) ) {
		return $wpdb->esc_like( $text );
	}

	return addcslashes( $text, '_%\\' );
}

/**
 * Escapes (backticks) MySQL identifiers (aka schema object names) - i.e. column names, table names, and database/index/alias/view etc names.
 * See https://dev.mysql.com/doc/refman/5.5/en/identifiers.html
 *
 * @param  string|array<string> $idents A single identifier or an array of identifiers.
 * @return string|array<string> An escaped string if given a string, or an array of escaped strings if given an array of strings.
 *
 * @phpstan-return ($idents is string ? string : array<string>)
 */
function esc_sql_ident( $idents ) {
	$backtick = static function ( $v ) {
		// Escape any backticks in the identifier by doubling.
		return '`' . str_replace( '`', '``', $v ) . '`';
	};
	if ( is_string( $idents ) ) {
		return $backtick( $idents );
	}
	return array_map( $backtick, $idents );
}

/**
 * Check whether a given string is a valid JSON representation.
 *
 * @param mixed  $argument       String to evaluate.
 * @param bool   $ignore_scalars Optional. Whether to ignore scalar values.
 *                               Defaults to true.
 * @return bool Whether the provided string is a valid JSON representation.
 *
 * @phpstan-assert-if-true =non-empty-string $argument
 */
function is_json( $argument, $ignore_scalars = true ) {
	if ( ! is_string( $argument ) || '' === $argument ) {
		return false;
	}

	if ( $ignore_scalars && ! in_array( $argument[0], [ '{', '[' ], true ) ) {
		return false;
	}

	json_decode( $argument, true );

	return json_last_error() === JSON_ERROR_NONE;
}

/**
 * Parse known shell arrays included in the $assoc_args array.
 *
 * Values are not necessarily strings: a flag arrives as boolean true, and a
 * key that was already parsed arrives as an array. Only the keys named in
 * $array_arguments are considered, and only when they hold a JSON string -
 * is_json() rejects everything else - so other values are returned untouched.
 *
 * @param array<string, mixed> $assoc_args      Associative array of arguments.
 * @param array<string>        $array_arguments Array of argument keys that should receive an
 *                                              array through the shell.
 * @return array<string, mixed>
 */
function parse_shell_arrays( $assoc_args, $array_arguments ) {
	if ( empty( $assoc_args ) || empty( $array_arguments ) ) {
		return $assoc_args;
	}

	foreach ( $array_arguments as $key ) {
		if ( array_key_exists( $key, $assoc_args ) && is_json( $assoc_args[ $key ] ) ) {
			// @phpstan-ignore cast.useless
			$assoc_args[ $key ] = json_decode( (string) $assoc_args[ $key ], true );
		}
	}

	return $assoc_args;
}

/**
 * Describe a callable as a string.
 *
 * @param callable $callable The callable to describe.
 * @return string String description of the callable.
 */
function describe_callable( $callable ) {
	try {
		if ( $callable instanceof Closure ) {
			$reflection = new ReflectionFunction( $callable );

			return "Closure in file {$reflection->getFileName()} at line {$reflection->getStartLine()}";
		}

		if ( is_array( $callable ) ) {
			if ( is_object( $callable[0] ) ) {
				return sprintf(
					'%s->%s()',
					get_class( $callable[0] ),
					(string) $callable[1]
				);
			}

			return sprintf( '%s::%s()', (string) $callable[0], (string) $callable[1] );
		}

		return gettype( $callable );
	} catch ( Exception $exception ) {
		return 'Callable of unknown type';
	}
}

/**
 * Checks if the given class and method pair is a valid callable.
 *
 * This accommodates changes to `is_callable()` in PHP 8 that mean an array of a
 * classname and instance method is no longer callable.
 *
 * @param mixed $pair The class and method pair to check.
 * @return bool
 *
 * @phpstan-assert-if-true array{0: class-string|object, 1: string} $pair
 */
function is_valid_class_and_method_pair( $pair ) {
	if ( ! is_array( $pair ) || 2 !== count( $pair ) ) {
		return false;
	}

	if ( ! is_string( $pair[0] ) || ! is_string( $pair[1] ) ) {
		return false;
	}

	if ( ! class_exists( $pair[0] ) ) {
		return false;
	}

	if ( ! method_exists( $pair[0], $pair[1] ) ) {
		return false;
	}

	return true;
}

/**
 * Pluralizes a noun in a grammatically correct way.
 *
 * @param string   $noun  Noun to be pluralized. Needs to be in singular form.
 * @param int|null $count Optional. Count of the nouns, to decide whether to
 *                        pluralize. Will pluralize unconditionally if none
 *                        provided.
 * @return string Pluralized noun.
 */
function pluralize( $noun, $count = null ) {
	if ( 1 === $count ) {
		return $noun;
	}

	return Inflector::pluralize( $noun );
}

/**
 * Return the detected database type.
 *
 * Can be either 'sqlite' (if in a WordPress installation with the SQLite drop-in),
 * 'mysql', or 'mariadb'.
 *
 * @return string Database type.
 */
function get_db_type() {
	static $db_type = null;

	if ( defined( 'SQLITE_DB_DROPIN_VERSION' ) ) {
		return 'sqlite';
	}

	if ( null !== $db_type ) {
		return $db_type;
	}

	$db_type = 'mysql';

	// Detecting MariaDB runs the client binary. Without proc_open(), keep the default.
	if ( ! check_proc_available( null, true ) ) {
		return $db_type;
	}

	$binary = get_mysql_binary_path();

	if ( '' !== $binary ) {
		$version_output = get_binary_version_output( $binary );

		if ( null !== $version_output ) {
			$db_type = ( false !== strpos( $version_output, 'MariaDB' ) ) ? 'mariadb' : 'mysql';
		}
	}

	return $db_type;
}

/**
 * Get the output of `<binary> --version`, running it at most once per binary.
 *
 * @param string $binary Path to the binary.
 * @return string|null Output, or null if the command failed.
 */
function get_binary_version_output( $binary ) {
	static $outputs = [];

	if ( ! array_key_exists( $binary, $outputs ) ) {
		$result             = Process::create( escapeshellarg( $binary ) . ' --version', null, null )->run();
		$outputs[ $binary ] = 0 === $result->return_code ? $result->stdout : null;
	}

	return $outputs[ $binary ];
}

/**
 * Find an executable in the directories listed in the PATH environment variable.
 *
 * Equivalent to `which <name>`, without spawning a process.
 *
 * @param string $name Executable name.
 * @return string Path to the executable, or an empty string if not found.
 */
function find_executable( $name ) {
	foreach ( explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ) as $dir ) {
		if ( '' === $dir ) {
			continue;
		}

		$candidate = rtrim( $dir, '/' ) . '/' . $name;
		if ( is_file( $candidate ) && is_executable( $candidate ) ) {
			return $candidate;
		}
	}

	return '';
}

/**
 * Get the path to the MySQL or MariaDB binary.
 *
 * If the MySQL binary is provided by MariaDB (as determined by the version string),
 * prefers the actual MariaDB binary.
 *
 * @since 2.12.0 Now also checks for MariaDB.
 *
 * @return string Path to the MySQL/MariaDB binary, or an empty string if not found.
 */
function get_mysql_binary_path() {
	static $path = null;

	if ( null !== $path ) {
		return $path;
	}

	$path = '';

	if ( is_windows() ) {
		$mysql          = Process::create( 'where mysql', null, null )->run();
		$mariadb        = Process::create( 'where mariadb', null, null )->run();
		$mysql_binary   = 0 === $mysql->return_code ? trim( explode( "\n", $mysql->stdout )[0] ) : '';
		$mariadb_binary = 0 === $mariadb->return_code ? trim( explode( "\n", $mariadb->stdout )[0] ) : '';
	} else {
		$mysql_binary   = find_executable( 'mysql' );
		$mariadb_binary = find_executable( 'mariadb' );
	}

	if ( '' !== $mysql_binary ) {
		$version_output = get_binary_version_output( $mysql_binary );
		if ( null !== $version_output ) {
			$path = $mysql_binary;
			// It's actually MariaDB disguised as MySQL.
			if ( false !== strpos( $version_output, 'MariaDB' ) && '' !== $mariadb_binary && null !== get_binary_version_output( $mariadb_binary ) ) {
				$path = $mariadb_binary;
			}
		}
	}

	if ( '' === $path && '' !== $mariadb_binary && null !== get_binary_version_output( $mariadb_binary ) ) {
		$path = $mariadb_binary;
	}

	return $path;
}

/**
 * Get the version of the MySQL or MariaDB database.
 *
 * @since 2.12.0 Now also checks for MariaDB.
 *
 * @return string Version of the MySQL/MariaDB database,
 *                or an empty string if not found.
 */
function get_mysql_version() {
	static $version = null;

	if ( null !== $version ) {
		return $version;
	}

	$version = '';

	$db_type = get_db_type();

	if ( 'sqlite' !== $db_type ) {
		$result = Process::create( force_env_on_nix_systems( "$db_type --version" ), null, null )->run();

		if ( 0 === $result->return_code ) {
			$version = trim( $result->stdout );
		}
	}

	return $version;
}

/**
 * Returns the correct `dump` command based on the detected database type.
 *
 * For MariaDB, prefers `mariadb-dump` (available since MariaDB 10.5) but falls
 * back to `mysqldump` if the command is not found on the system.
 *
 * @return string The appropriate dump command, or an empty string if not found.
 */
function get_sql_dump_command() {
	static $command = null;

	if ( null !== $command ) {
		return $command;
	}

	$command = '';

	if ( is_windows() ) {
		$mariadb        = Process::create( 'where mariadb-dump', null, null )->run();
		$mysql          = Process::create( 'where mysqldump', null, null )->run();
		$mariadb_binary = 0 === $mariadb->return_code ? trim( explode( "\n", $mariadb->stdout )[0] ) : '';
		$mysql_binary   = 0 === $mysql->return_code ? trim( explode( "\n", $mysql->stdout )[0] ) : '';
	} else {
		$mariadb_binary = find_executable( 'mariadb-dump' );
		$mysql_binary   = find_executable( 'mysqldump' );
	}

	if ( 'mariadb' === get_db_type() && '' !== $mariadb_binary ) {
		$result = Process::create( escapeshellarg( $mariadb_binary ) . ' --version', null, null )->run();
		if ( 0 === $result->return_code ) {
			$command = $mariadb_binary;
		}
	}

	if ( '' === $command && '' !== $mysql_binary ) {
		$result = Process::create( escapeshellarg( $mysql_binary ) . ' --version', null, null )->run();
		if ( 0 === $result->return_code ) {
			$command = $mysql_binary;
		}
	}

	if ( '' === $command && '' !== $mariadb_binary ) {
		$result = Process::create( escapeshellarg( $mariadb_binary ) . ' --version', null, null )->run();
		if ( 0 === $result->return_code ) {
			$command = $mariadb_binary;
		}
	}

	return $command;
}

/**
 * Returns the correct `check` command based on the detected database type.
 *
 * For MariaDB, prefers `mariadb-check` (available since MariaDB 10.5) but falls
 * back to `mysqlcheck` if the command is not found on the system.
 *
 * @return string The appropriate check command, or an empty string if not found.
 */
function get_sql_check_command() {
	static $command = null;

	if ( null !== $command ) {
		return $command;
	}

	$command = '';

	if ( is_windows() ) {
		$mariadb        = Process::create( 'where mariadb-check', null, null )->run();
		$mysql          = Process::create( 'where mysqlcheck', null, null )->run();
		$mariadb_binary = 0 === $mariadb->return_code ? trim( explode( "\n", $mariadb->stdout )[0] ) : '';
		$mysql_binary   = 0 === $mysql->return_code ? trim( explode( "\n", $mysql->stdout )[0] ) : '';
	} else {
		$mariadb_binary = find_executable( 'mariadb-check' );
		$mysql_binary   = find_executable( 'mysqlcheck' );
	}

	if ( 'mariadb' === get_db_type() && '' !== $mariadb_binary ) {
		$result = Process::create( escapeshellarg( $mariadb_binary ) . ' --version', null, null )->run();
		if ( 0 === $result->return_code ) {
			$command = $mariadb_binary;
		}
	}

	if ( '' === $command && '' !== $mysql_binary ) {
		$result = Process::create( escapeshellarg( $mysql_binary ) . ' --version', null, null )->run();
		if ( 0 === $result->return_code ) {
			$command = $mysql_binary;
		}
	}

	if ( '' === $command && '' !== $mariadb_binary ) {
		$result = Process::create( escapeshellarg( $mariadb_binary ) . ' --version', null, null )->run();
		if ( 0 === $result->return_code ) {
			$command = $mariadb_binary;
		}
	}

	return $command;
}

/**
 * Get the SQL modes of the MySQL session.
 *
 * @return string[] Array of SQL modes, or an empty array if they couldn't be
 *                  read.
 */
function get_sql_modes() {
	static $sql_modes = null;

	if ( null !== $sql_modes ) {
		return $sql_modes;
	}

	$binary = get_mysql_binary_path();

	if ( '' === $binary ) {
		$sql_modes = [];
	} else {
		$result = Process::create( escapeshellarg( $binary ) . ' --no-auto-rehash --batch --skip-column-names --execute="SELECT @@SESSION.sql_mode"', null, null )->run();

		if ( 0 !== $result->return_code ) {
			$sql_modes = [];
		} else {
			$split_lines = preg_split( "/\r\n|\n|\r/", $result->stdout );
			$sql_modes   = array_filter(
				array_map(
					'trim',
					$split_lines ?: []
				)
			);
		}
	}

	return $sql_modes;
}

/**
 * Get an environment variable value, with config file fallback.
 *
 * Checks the actual environment variable first, then falls back to
 * values defined in the 'env' configuration key in wp-cli.yml.
 *
 * @param string $name Environment variable name.
 * @return string|false The value of the environment variable, or false if not set.
 */
function get_env_or_config( $name ) {
	$env_value = getenv( $name );
	if ( false !== $env_value ) {
		return $env_value;
	}

	// Try to get from config file
	$runner = WP_CLI::get_runner();
	if ( $runner && isset( $runner->extra_config['env'] ) && is_array( $runner->extra_config['env'] ) && isset( $runner->extra_config['env'][ $name ] ) ) {
		// @phpstan-ignore cast.string
		return (string) $runner->extra_config['env'][ $name ];
	}

	return false;
}

/**
 * Get the WP-CLI cache directory.
 *
 * @return string
 */
function get_cache_dir() {
	$home      = Path::get_home_dir();
	$cache_dir = get_env_or_config( 'WP_CLI_CACHE_DIR' );
	return $cache_dir ? : "$home/.wp-cli/cache";
}

/**
 * Check whether any input is passed to STDIN.
 *
 * @return bool
 */
function has_stdin() {
	// Use fstat() to detect character devices (S_IFCHR), which includes
	// both interactive terminals (TTY) and /dev/null (NUL on Windows). In
	// non-interactive environments (cron, atd, puppet exec), STDIN is often
	// connected to /dev/null, which stream_select() incorrectly reports as
	// readable (since EOF is immediately available). For the purposes of this
	// helper, character devices are treated as "no stdin" to avoid
	// blocking on interactive input or misdetecting /dev/null as input.
	$stat      = fstat( STDIN );
	$file_type = false !== $stat ? ( $stat['mode'] & 0170000 ) : null;
	if ( false !== $stat ) {
		// S_IFMT  (0170000): bitmask to extract the POSIX file type.
		// S_IFCHR (0020000): file type constant for character devices.
		// S_IFIFO (0010000): file type constant for pipes (FIFO).
		// S_IFREG (0100000): file type constant for regular files.
		if ( 0020000 === $file_type ) {
			return false;
		}

		// Regular files with a non-zero size definitely have input available.
		// On Windows, stream_select() delegates to WaitForMultipleObjects(),
		// which does not report redirected regular files as readable (stalling
		// 100 ms before returning 0), reports empty open pipes as ready prior
		// to PHP 8.5 (php/php-src#16889), and still reports closed empty pipes
		// as ready. fstat() reports the file size for regular files and the
		// currently queued readable byte count for pipes on Windows.
		if ( 0100000 === $file_type ) {
			if ( $stat['size'] > 0 ) {
				return true;
			}

			if ( is_windows() ) {
				return false;
			}
		} elseif ( is_windows() && 0010000 === $file_type ) {
			return $stat['size'] > 0;
		}
	}

	$handle = fopen( 'php://stdin', 'r' );
	if ( ! $handle ) {
		return false;
	}

	// On Unix, stream_select() reports EOF on an empty regular file as readable.
	// However, pseudo-files under Linux's /proc or /sys also report S_IFREG
	// with size 0 while still yielding data on read. Peek a single byte on
	// seekable zero-size regular files and rewind so real empty files return
	// false without breaking readable pseudo-files.
	if ( 0100000 === $file_type ) {
		$meta = stream_get_meta_data( $handle );
		$pos  = $meta['seekable'] ? ftell( $handle ) : false;
		if ( false !== $pos ) {
			stream_set_read_buffer( $handle, 0 );
			$chunk = fread( $handle, 1 );
			if ( false !== $chunk && '' !== $chunk ) {
				fseek( $handle, $pos, SEEK_SET );
				fclose( $handle );
				return true;
			}

			fclose( $handle );
			return false;
		}
	}

	$read    = array( $handle );
	$write   = null;
	$except  = null;
	$streams = stream_select( $read, $write, $except, 0 );

	fclose( $handle );

	return 1 === $streams;
}

/**
 * Return description of WP_CLI hooks used in @when tag
 *
 *  @param string $hook Name of WP_CLI hook
 *
 * @return string|null
 */
function get_hook_description( $hook ) {
	$events = [
		'find_command_to_run_pre'     => 'just before WP-CLI finds the command to run.',
		'before_registering_contexts' => 'before the contexts are registered.',
		'before_wp_load'              => 'just before the WP load process begins.',
		'before_wp_config_load'       => 'after wp-config.php has been located.',
		'after_wp_config_load'        => 'after wp-config.php has been loaded into scope.',
		'after_wp_load'               => 'just after the WP load process has completed.',
	];

	if ( array_key_exists( $hook, $events ) ) {
		return $events[ $hook ];
	}
	return null;
}

/**
 * Escape a value for CSV output.
 *
 * Values that start with the following characters are escaping with a single
 * quote: =, +, -, @, TAB (0x09) and CR (0x0D).
 *
 * @param string $value Value to escape.
 * @return string Escaped value.
 */
function escape_csv_value( $value ) {
	if ( null === $value ) {
		return '';
	}

	// Convert to string if not already
	$value = (string) $value;

	if (
		in_array(
			substr( $value, 0, 1 ),
			[ '=', '+', '-', '@', "\t", "\r" ],
			true
		)
	) {
		return "'{$value}";
	}

	return $value;
}

/**
 * Convert a size in bytes to a human-readable format.
 *
 * @param int|float|string $bytes    Size in bytes.
 * @param int       $decimals Optional. Number of decimal places to round to. Default 0.
 * @param string    $unit     Optional. Specific unit to use. Default is auto-detect.
 * @return string Human-readable size.
 */
function format_bytes_string( $bytes, $decimals = 0, $unit = '' ) {
	if ( is_string( $bytes ) ) {
		$bytes = (float) $bytes;
	}
	// Avoid an (int) cast here: casting a float that is out of the integer
	// range (e.g. 1.5e26) triggers a warning on PHP 8.5+.
	if ( abs( (float) $bytes ) < 1 ) {
		return '0 B';
	}

	$sizes = [ 'B', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB' ];

	// Use absolute value for calculating log exponent metrics cleanly.
	$abs_bytes = abs( (float) $bytes );

	// Resolve the specific target unit manually.
	$size_key = false;
	if ( ! empty( $unit ) ) {
		$unit     = strtoupper( $unit );
		$size_key = array_search( $unit, $sizes, true );
	}

	// Calculate and bound the auto-detect unit size string if no valid unit was requested.
	if ( false === $size_key ) {
		$size_key = (int) floor( log( $abs_bytes ) / log( 1000 ) );
		$size_key = min( $size_key, count( $sizes ) - 1 ); // Prevent out of bounds

		$unit = $sizes[ $size_key ];
	}

	$divisor = pow( 1000, $size_key );

	return round( $bytes / $divisor, $decimals ) . ' ' . $unit;
}

/**
 * Get the path to the trusted project configurations store.
 *
 * The store is the `trusted-configs.json` file next to the global configuration
 * file: in the directory of `WP_CLI_CONFIG_PATH` when that is set, in
 * `~/.wp-cli/` otherwise. Resolving the path never creates the global
 * configuration file, as this runs on every trust check, including denied ones.
 *
 * @return string Path to the store, or an empty string when it cannot be determined.
 */
function get_trusted_configs_file_path() {
	$global_config_path = (string) getenv( 'WP_CLI_CONFIG_PATH' );

	if ( '' === $global_config_path ) {
		$home = Path::get_home_dir();
		if ( '' === $home ) {
			return '';
		}
		$global_config_path = $home . '/.wp-cli/config.yml';
	}

	return rtrim( dirname( $global_config_path ), '/\\' ) . DIRECTORY_SEPARATOR . 'trusted-configs.json';
}

/**
 * Check whether a POSIX `stat()`/`lstat()`/`fstat()` result is safe for a
 * trusted project configurations store file (or its lock file).
 *
 * Requires a regular file that is not group- or world-writable and, when the
 * POSIX extension is available, is owned by the current effective user or root.
 *
 * @param array{mode: int, uid: int, ...} $stat Stat array containing `mode` and `uid`.
 * @return bool True when safe, false otherwise.
 */
function is_trusted_configs_stat_safe( array $stat ) {
	// S_IFREG (0100000) regular file only; reject group- and world-writable bits (0022).
	if ( 0100000 !== ( $stat['mode'] & 0170000 ) || 0 !== ( $stat['mode'] & 0022 ) ) {
		return false;
	}

	if ( function_exists( 'posix_geteuid' ) ) {
		$euid = posix_geteuid();
		if ( 0 !== $stat['uid'] && $euid !== $stat['uid'] ) {
			return false;
		}
	}

	return true;
}

/**
 * Check whether a POSIX `stat()` result is safe for the directory containing
 * the trusted project configurations store.
 *
 * Requires a directory that is not group- or world-writable and, when the
 * POSIX extension is available, is owned by the current effective user or root,
 * so another local user cannot plant or swap the lock file or trust store.
 *
 * @param array{mode: int, uid: int, ...} $stat Stat array containing `mode` and `uid`.
 * @return bool True when safe, false otherwise.
 */
function is_trusted_configs_dir_stat_safe( array $stat ) {
	// S_IFDIR (0040000) directory only; reject group- and world-writable bits (0022).
	if ( 0040000 !== ( $stat['mode'] & 0170000 ) || 0 !== ( $stat['mode'] & 0022 ) ) {
		return false;
	}

	if ( function_exists( 'posix_geteuid' ) ) {
		$euid = posix_geteuid();
		if ( 0 !== $stat['uid'] && $euid !== $stat['uid'] ) {
			return false;
		}
	}

	return true;
}

/**
 * Acquire an exclusive lock on the trust-store lock file within a bounded wait.
 *
 * Uses non-blocking `flock()` with short sleeps so a stuck or hostile lock
 * holder cannot hang the command indefinitely.
 *
 * @param resource $lock_fp         Open file handle for the lock file.
 * @param float    $timeout_seconds Optional. Maximum seconds to wait. Default 2.0.
 * @return bool True when the lock was acquired, false on timeout or error.
 */
function acquire_trusted_configs_lock( $lock_fp, $timeout_seconds = 2.0 ) {
	$sleep_us     = 50000; // 50ms.
	$timeout      = max( 0.0, $timeout_seconds );
	$deadline     = microtime( true ) + $timeout;
	$max_attempts = (int) ceil( ( $timeout * 1000000 ) / $sleep_us ) + 1;

	for ( $attempt = 0; $attempt < $max_attempts; ++$attempt ) {
		$would_block = 0;
		if ( flock( $lock_fp, LOCK_EX | LOCK_NB, $would_block ) ) {
			return true;
		}
		if ( ! is_windows() && 0 === $would_block ) {
			return false;
		}
		if ( microtime( true ) >= $deadline || $attempt + 1 >= $max_attempts ) {
			return false;
		}
		usleep( $sleep_us );
	}

	return false;
}

/**
 * Safely read an existing trusted project configurations store file.
 *
 * Rejects symlinks and, on POSIX systems, files that are group- or
 * world-writable or owned by another non-root user. Also verifies the opened
 * descriptor matches the `lstat()` entry so another local user cannot plant or
 * swap in a `trusted-configs.json` (for example in a shared sticky-bit
 * directory such as `/tmp` when `WP_CLI_CONFIG_PATH` points there).
 *
 * @param string $file_path Path to `trusted-configs.json`.
 * @return string|false File contents, or false when missing, unreadable, or unsafe.
 */
function read_trusted_configs_file( $file_path ) {
	if ( '' === $file_path ) {
		return false;
	}

	clearstatcache( true, $file_path );

	if ( is_link( $file_path ) || ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
		return false;
	}

	if ( is_windows() ) {
		return @file_get_contents( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	$lstat = @lstat( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( false === $lstat || ! is_trusted_configs_stat_safe( $lstat ) ) {
		return false;
	}

	$fp = @fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( false === $fp ) {
		return false;
	}

	try {
		$fstat = fstat( $fp );
		if ( false === $fstat
			|| $fstat['dev'] !== $lstat['dev']
			|| $fstat['ino'] !== $lstat['ino']
			|| ! is_trusted_configs_stat_safe( $fstat )
		) {
			return false;
		}

		return stream_get_contents( $fp );
	} finally {
		fclose( $fp );
	}
}

/**
 * Load trusted project configurations from the JSON store.
 *
 * @return array<string, string> Map of canonical project config path to SHA-256 hash.
 */
function load_trusted_configs() {
	$file_path = get_trusted_configs_file_path();
	$content   = read_trusted_configs_file( $file_path );
	if ( false === $content || '' === trim( $content ) ) {
		return [];
	}
	$data = json_decode( $content, true );
	if ( ! is_array( $data ) ) {
		return [];
	}

	$trusted_configs = [];
	foreach ( $data as $config_path => $hash ) {
		if ( is_string( $config_path ) && is_string( $hash ) ) {
			$trusted_configs[ $config_path ] = $hash;
		}
	}

	return $trusted_configs;
}

/**
 * Interpret a scalar `trust-project-config` value as a boolean.
 *
 * @param mixed $value Value from a config file, the command line or the environment.
 * @return bool|null True or false for a recognised boolean spelling, null for anything else.
 */
function parse_trust_setting_bool( $value ) {
	if ( is_bool( $value ) ) {
		return $value;
	}
	if ( is_int( $value ) ) {
		if ( 1 === $value ) {
			return true;
		}
		if ( 0 === $value ) {
			return false;
		}
		return null;
	}
	if ( is_string( $value ) ) {
		$value = strtolower( trim( $value ) );
		if ( in_array( $value, [ '1', 'true', 'yes' ], true ) ) {
			return true;
		}
		if ( in_array( $value, [ '0', 'false', 'no' ], true ) ) {
			return false;
		}
	}
	return null;
}

/**
 * Split a comma-separated `trust-project-config` string into entries.
 *
 * Entries may be wrapped in double quotes (with `""` representing a literal
 * double quote) so paths containing commas or leading quotes are preserved
 * unambiguously without colliding with Windows backslash separators. Empty
 * entries and malformed quoted entries are dropped rather than resolving to
 * the current directory or splitting into unintended paths.
 *
 * @param string $value Raw setting string.
 * @return array<int, string> Parsed, non-empty entries.
 */
function split_trust_setting_list( $value ) {
	$value   = (string) $value;
	$entries = [];
	$len     = strlen( $value );
	$pos     = 0;

	while ( $pos < $len ) {
		while ( $pos < $len && ctype_space( $value[ $pos ] ) ) {
			++$pos;
		}

		if ( $pos >= $len ) {
			break;
		}

		if ( '"' === $value[ $pos ] ) {
			++$pos;
			$entry  = '';
			$closed = false;

			while ( $pos < $len ) {
				$ch = $value[ $pos ];
				if ( '"' === $ch ) {
					if ( ( $pos + 1 ) < $len && '"' === $value[ $pos + 1 ] ) {
						$entry .= '"';
						$pos   += 2;
						continue;
					}
					$closed = true;
					++$pos;
					break;
				}
				$entry .= $ch;
				++$pos;
			}

			if ( ! $closed ) {
				// Unterminated quote: fail closed instead of splitting on commas inside it.
				break;
			}

			while ( $pos < $len && ctype_space( $value[ $pos ] ) ) {
				++$pos;
			}

			if ( $pos < $len && ',' !== $value[ $pos ] ) {
				// Unexpected characters after the closing quote: drop this malformed entry.
				$next_comma = strpos( $value, ',', $pos );
				if ( false === $next_comma ) {
					break;
				}
				$pos = $next_comma + 1;
				continue;
			}

			if ( $pos < $len && ',' === $value[ $pos ] ) {
				++$pos;
			}

			if ( '' !== trim( $entry ) ) {
				$entries[] = $entry;
			}
			continue;
		}

		$next_comma = strpos( $value, ',', $pos );
		if ( false === $next_comma ) {
			$entry = trim( substr( $value, $pos ) );
			$pos   = $len;
		} else {
			$entry = trim( substr( $value, $pos, $next_comma - $pos ) );
			$pos   = $next_comma + 1;
		}

		if ( '' !== $entry ) {
			$entries[] = $entry;
		}
	}

	return $entries;
}

/**
 * Normalise a `trust-project-config` value.
 *
 * Accepts a boolean, a path, a comma-separated list of paths, or an array of any
 * of these, and reduces it to a single decision. Empty entries, e.g. from a
 * trailing comma or from `--trust-project-config=`, are dropped rather than
 * being resolved to the current directory. A denial wins over an allowance
 * from the same source.
 *
 * @param mixed $setting     Setting value from config, CLI, or environment.
 * @param bool  $split_lists Optional. Whether to split string entries on commas
 *                           using `split_trust_setting_list()`. Pass false when
 *                           entries have already been split (e.g. by Configurator)
 *                           so literal commas and surrounding whitespace in
 *                           resolved paths are preserved. Default true.
 * @return bool|array<int, string> True to trust every project configuration, false
 *                                 to trust none, or the list of trusted paths.
 */
function normalise_trust_setting( $setting, $split_lists = true ) {
	$paths     = [];
	$allow_all = false;

	foreach ( (array) $setting as $item ) {
		if ( is_array( $item ) ) {
			$normalised = normalise_trust_setting( $item, $split_lists );
			if ( false === $normalised ) {
				return false;
			}
			if ( true === $normalised ) {
				$allow_all = true;
				continue;
			}
			$paths = array_merge( $paths, $normalised );
			continue;
		}

		$bool = parse_trust_setting_bool( $item );
		if ( false === $bool ) {
			return false;
		}
		if ( true === $bool ) {
			$allow_all = true;
			continue;
		}
		if ( ! is_string( $item ) ) {
			continue;
		}

		$entries = $split_lists ? split_trust_setting_list( $item ) : [ $item ];
		foreach ( $entries as $entry ) {
			if ( '' === trim( $entry ) ) {
				continue;
			}
			$entry_bool = parse_trust_setting_bool( $entry );
			if ( false === $entry_bool ) {
				return false;
			}
			if ( true === $entry_bool ) {
				$allow_all = true;
				continue;
			}
			$paths[] = $entry;
		}
	}

	if ( $allow_all ) {
		return true;
	}

	return array_values( array_unique( $paths ) );
}

/**
 * Canonicalise a path for trust comparisons and as a key into the trust store.
 *
 * Directories are resolved with realpath(). For files, only the directory part
 * is resolved and the file name is kept as given: `require` directives are
 * resolved against the directory of the configuration file that was opened, so
 * a symlink `/evil/wp-cli.yml -> /safe/wp-cli.yml` loads `/evil/bootstrap.php`
 * and must not share the approval given to `/safe/wp-cli.yml`.
 *
 * @param string $path Path to a project configuration file or directory.
 * @return string Canonical path, or the path as given when it cannot be resolved.
 */
function normalise_trust_path( $path ) {
	$path = (string) $path;
	if ( '' === $path ) {
		return '';
	}

	$path = Path::expand_tilde( $path );

	if ( is_dir( $path ) ) {
		$real_dir = realpath( $path );
		return false !== $real_dir ? $real_dir : $path;
	}

	$real_dir = realpath( dirname( $path ) );
	if ( false === $real_dir ) {
		return $path;
	}

	return rtrim( $real_dir, '/\\' ) . DIRECTORY_SEPARATOR . Path::basename( $path );
}

/**
 * Whether a list of trusted paths covers a project configuration file.
 *
 * @param array<int, string> $trusted_paths Paths as given by the user.
 * @param string             $trust_key     Canonical path of the project configuration file.
 * @param string             $config_dir    Directory of the project configuration file.
 * @return bool
 */
function trust_paths_match( array $trusted_paths, $trust_key, $config_dir ) {
	foreach ( $trusted_paths as $trusted_path ) {
		if ( ! is_string( $trusted_path ) || '' === trim( $trusted_path ) ) {
			continue;
		}
		$canonical = normalise_trust_path( $trusted_path );
		if ( '' !== $canonical && ( $trust_key === $canonical || $config_dir === $canonical ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Compute the approval hash from a pre-read project configuration snapshot.
 *
 * A single file hashes to its plain SHA-256 so the stored value can be checked
 * with `sha256sum`. For multi-file chains (`_: inherit`), both the opened
 * canonical path (whose directory relative directives resolve against) and the
 * resolved realpath of every file are bound into the hash alongside its content
 * hash, so retargeting a symlink to a different file with identical bytes
 * invalidates the approval.
 *
 * @param array<int, array{path: string, realpath: string, hash: string}> $snapshot Loaded files in load order.
 * @return string SHA-256 hash, or an empty string when the snapshot is empty or incomplete.
 */
function hash_project_config_snapshot( array $snapshot ) {
	if ( [] === $snapshot ) {
		return '';
	}

	foreach ( $snapshot as $entry ) {
		if ( '' === $entry['path'] || '' === $entry['realpath'] || '' === $entry['hash'] ) {
			return '';
		}
	}

	if ( 1 === count( $snapshot ) ) {
		$first = reset( $snapshot );
		return $first['hash'];
	}

	$lines = [];
	foreach ( $snapshot as $entry ) {
		// Hash each path to a fixed-width digest so colons or newlines inside
		// file names cannot create ambiguous encodings.
		$lines[] = hash( 'sha256', $entry['path'] ) . ':' . hash( 'sha256', $entry['realpath'] ) . ':' . $entry['hash'];
	}

	return hash( 'sha256', implode( "\n", $lines ) );
}

/**
 * Compute the content hash of a project configuration.
 *
 * A project configuration can span several files through `_: inherit`, and
 * every one of them can carry gated directives, so the hash covers the whole
 * chain and each file's effective path identity. A single file hashes to its
 * plain SHA-256 so the stored value can be checked with `sha256sum`.
 *
 * @param array<int, string> $config_files Files that make up the project configuration, in load order.
 * @return string SHA-256 hash, or an empty string when a file cannot be hashed.
 */
function hash_project_config_files( array $config_files ) {
	$snapshot = [];
	foreach ( $config_files as $config_file ) {
		if ( ! is_string( $config_file ) ) {
			return '';
		}
		clearstatcache( true, dirname( $config_file ) );
		clearstatcache( true, $config_file );
		if ( ! is_file( $config_file ) || ! is_readable( $config_file ) ) {
			return '';
		}
		$opened_path = normalise_trust_path( $config_file );
		$real_path   = realpath( $config_file );
		if ( false === $real_path ) {
			$real_path = Path::inside_phar( $config_file ) ? $config_file : '';
		}
		$hash = hash_file( 'sha256', $config_file );
		if ( '' === $opened_path || '' === $real_path || false === $hash ) {
			return '';
		}
		$snapshot[] = [
			'path'     => $opened_path,
			'realpath' => $real_path,
			'hash'     => $hash,
		];
	}

	return hash_project_config_snapshot( $snapshot );
}

/**
 * Load a map of hash-bound project configuration entries propagated from a
 * parent WP-CLI process through an environment variable.
 *
 * Keys are SHA-256 digests of canonical trust keys so arbitrary file paths
 * (including commas, quotes, newlines, or non-UTF-8 bytes) round-trip without
 * delimiter ambiguity. Values are configuration snapshot SHA-256 hashes.
 *
 * @internal
 *
 * @param string $env_name Environment variable name to read.
 * @return array<string, string> Map of trust-key SHA-256 to snapshot SHA-256.
 */
function load_propagated_trust_hashes( $env_name ) {
	$raw = getenv( $env_name );
	if ( false === $raw || '' === $raw ) {
		return [];
	}

	$data = json_decode( $raw, true );
	if ( ! is_array( $data ) ) {
		return [];
	}

	$entries = [];
	foreach ( $data as $key_hash => $content_hash ) {
		if ( is_string( $key_hash ) && is_string( $content_hash )
			&& 1 === preg_match( '/\A[a-f0-9]{64}\z/', $key_hash )
			&& 1 === preg_match( '/\A[a-f0-9]{64}\z/', $content_hash )
		) {
			$entries[ $key_hash ] = $content_hash;
		}
	}

	return $entries;
}

/**
 * Record a hash-bound project configuration entry in the process environment so
 * child WP-CLI commands inherit it for that exact snapshot only.
 *
 * @internal
 *
 * @param string $env_name      Environment variable name to update.
 * @param string $trust_key     Canonical path of the project configuration file.
 * @param string $snapshot_hash SHA-256 snapshot hash of the configuration chain.
 * @return void
 */
function propagate_project_config_trust_hash( $env_name, $trust_key, $snapshot_hash ) {
	if ( '' === $trust_key || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $snapshot_hash ) ) {
		return;
	}

	$entries                                 = load_propagated_trust_hashes( $env_name );
	$entries[ hash( 'sha256', $trust_key ) ] = $snapshot_hash;
	$encoded                                 = json_encode( $entries );
	if ( false === $encoded ) {
		return;
	}

	putenv( $env_name . '=' . $encoded );

	// Keep $_ENV in sync when it is already populated so WP_CLI::launch() does
	// not overwrite the updated value with a stale entry from process startup.
	if ( ! empty( $_ENV ) ) {
		$_ENV[ $env_name ] = $encoded;
	}
}

/**
 * Load hash-bound project configuration approvals propagated from a parent
 * WP-CLI process that obtained interactive confirmation.
 *
 * @return array<string, string> Map of trust-key SHA-256 to approved snapshot SHA-256.
 */
function load_propagated_trust_approvals() {
	return load_propagated_trust_hashes( 'WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS' );
}

/**
 * Record an interactive project configuration approval in the process
 * environment so child WP-CLI commands inherit it for that exact snapshot only.
 *
 * @param string $trust_key     Canonical path of the approved project configuration file.
 * @param string $snapshot_hash SHA-256 snapshot hash of the approved configuration chain.
 * @return void
 */
function propagate_project_config_trust_approval( $trust_key, $snapshot_hash ) {
	propagate_project_config_trust_hash( 'WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS', $trust_key, $snapshot_hash );
}

/**
 * Ask the user whether a project configuration should be trusted.
 *
 * @param string             $safe_config_path Path of the configuration file, already escaped for terminal output.
 * @param array<int, string> $directives       Gated directives found in the configuration.
 * @param bool               $hash_mismatch    Whether the file was trusted before but has changed since.
 * @param resource|null      $input            Optional. Stream to read the answer from. Defaults to STDIN.
 * @param resource|null      $output           Optional. Stream to write the prompt to. Defaults to STDERR.
 * @return string 'y' to allow once, 'a' to allow always, 'n' to deny.
 */
function prompt_project_config_trust( $safe_config_path, array $directives, $hash_mismatch = false, $input = null, $output = null ) {
	$input  = is_resource( $input ) ? $input : STDIN;
	$output = is_resource( $output ) ? $output : STDERR;

	if ( $hash_mismatch ) {
		fwrite( $output, sprintf( "Warning: Project configuration file '%s' has been modified since it was trusted.\n", $safe_config_path ) );
	}
	fwrite( $output, sprintf( "Project configuration '%s' contains directive(s) that require trust:\n", $safe_config_path ) );
	foreach ( $directives as $directive ) {
		// Directive contents are attacker-controlled, so never render them to the terminal unescaped.
		fwrite( $output, '  - ' . addcslashes( trim( (string) $directive ), "\0..\37\177..\377" ) . "\n" );
	}
	fwrite( $output, 'Do you trust this project configuration? [y/n/a] (y: allow once, a: allow always, n: deny): ' );

	$answer = fgets( $input );
	$answer = false === $answer ? '' : strtolower( trim( $answer ) );

	if ( in_array( $answer, [ 'a', 'always' ], true ) ) {
		return 'a';
	}
	if ( in_array( $answer, [ 'y', 'yes' ], true ) ) {
		return 'y';
	}
	return 'n';
}

/**
 * Check whether a project configuration file is trusted to have its directives acted upon.
 *
 * Trust is granted by the first of these sources that decides:
 *
 * 1. `--trust-project-config` on the command line.
 * 2. `trust-project-config` in the global config file, then in the system config file.
 * 3. The trust store (`trusted-configs.json` next to the global config file),
 *    which maps a configuration file to the content hash it was trusted with.
 * 4. The `WP_CLI_TRUST_PROJECT_CONFIG` environment variable.
 * 5. A hash-bound approval propagated from a parent WP-CLI process's prompt.
 * 6. An interactive prompt, when STDIN, STDOUT, and STDERR are all TTYs.
 *
 * A `false` from any of the first four sources denies immediately. Outside a TTY,
 * an undecided configuration prints a warning (unless running `cli completions`,
 * silenced by the operator's `--quiet` or global/system `quiet`, or already
 * warned for the same snapshot in a parent WP-CLI process) and continues in 3.x
 * (this will become an error in WP-CLI 4.0.0); `--yes` does not grant trust.
 *
 * @param string             $project_config_path Path to the project config file.
 * @param array<int, string> $directives          Human-readable list of the gated directives.
 * @param string             $directive_type      Type of directive, or a generic label.
 * @param array<int, string> $config_files        Optional. Files that make up the project
 *                                                configuration (the file itself and everything it
 *                                                inherits from), in load order. Defaults to the
 *                                                project config file alone.
 * @param string|null        $snapshot_hash       Optional. Precomputed approval hash of the exact
 *                                                configuration bytes that were parsed. When null,
 *                                                the files are hashed from disk.
 * @return bool True if trusted, false if undecided in a non-interactive run
 *              (allowed with a warning); exits with an error if denied.
 */
function check_project_config_trust( $project_config_path, array $directives, $directive_type = 'project configuration', array $config_files = [], $snapshot_hash = null ) {
	if ( empty( $project_config_path ) || empty( $directives ) ) {
		return true;
	}

	$runner       = \WP_CLI::get_runner();
	$trust_key    = normalise_trust_path( $project_config_path );
	$config_dir   = dirname( $trust_key );
	$config_files = [] === $config_files ? [ $project_config_path ] : $config_files;
	$current_hash = null === $snapshot_hash ? hash_project_config_files( $config_files ) : (string) $snapshot_hash;

	// The path is attacker-controlled, so never render it to the terminal unescaped.
	$safe_config_path = addcslashes( $trust_key, "\0..\37\177..\377" );

	// 1. The command line, then 2. the global and the system config file, in that
	// order. The values were snapshotted before the project config was merged, so
	// a project config cannot grant itself trust. A source with a boolean decides;
	// a source that only lists paths falls through to the next one unless it
	// matches. Config-file entries were already split and absolutized by
	// Configurator, so do not re-split them on commas.
	$sources = [];
	if ( $runner && isset( $runner->runtime_config['trust-project-config'] ) && [] !== $runner->runtime_config['trust-project-config'] ) {
		$sources[] = [ $runner->runtime_config['trust-project-config'], '--trust-project-config', true ];
	}
	if ( $runner ) {
		foreach ( $runner->get_trust_config_sources() as $source => $values ) {
			if ( [] !== $values ) {
				$sources[] = [ $values, "trust-project-config setting in {$source} config", false ];
			}
		}
	}

	foreach ( $sources as $source ) {
		list( $value, $source_label, $split_lists ) = $source;

		$res = normalise_trust_setting( $value, $split_lists );
		if ( true === $res ) {
			return true;
		}
		if ( false === $res ) {
			\WP_CLI::error( sprintf( "Execution of '%s' directives rejected by %s.", $directive_type, $source_label ) );
		}
		if ( trust_paths_match( $res, $trust_key, $config_dir ) ) {
			return true;
		}
	}

	// 3. The trust store, matching on the content hash of the whole configuration.
	$hash_mismatch   = false;
	$trusted_configs = load_trusted_configs();
	if ( isset( $trusted_configs[ $trust_key ] ) && '' !== $trusted_configs[ $trust_key ] ) {
		if ( '' !== $current_hash && hash_equals( $trusted_configs[ $trust_key ], $current_hash ) ) {
			return true;
		}
		$hash_mismatch = true;
	}

	// 4. The WP_CLI_TRUST_PROJECT_CONFIG environment variable.
	$env_trust = getenv( 'WP_CLI_TRUST_PROJECT_CONFIG' );
	if ( false !== $env_trust && '' !== trim( $env_trust ) ) {
		$res = normalise_trust_setting( $env_trust );
		if ( true === $res ) {
			return true;
		}
		if ( false === $res ) {
			\WP_CLI::error( sprintf( "Execution of '%s' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.", $directive_type ) );
		}
		if ( trust_paths_match( $res, $trust_key, $config_dir ) ) {
			return true;
		}
	}

	// 5. Hash-bound approval propagated from a parent WP-CLI process's prompt.
	$propagated_approvals = load_propagated_trust_approvals();
	$trust_key_hash       = hash( 'sha256', $trust_key );
	if ( isset( $propagated_approvals[ $trust_key_hash ] ) ) {
		if ( '' !== $current_hash && hash_equals( $propagated_approvals[ $trust_key_hash ], $current_hash ) ) {
			return true;
		}
		$hash_mismatch = true;
	}

	// 6. Nothing decided. Ask when there is someone to ask and the prompt (written
	// to STDERR) will actually be visible; otherwise warn and continue in 3.x
	// (this will become an error in WP-CLI 4.0.0).
	$is_interactive = is_interactive() && defined( 'STDERR' ) && stream_isatty( STDERR );

	if ( ! $is_interactive ) {
		// Tab completion scripts capture STDOUT while leaving STDERR attached to
		// the terminal, so printing a warning here would corrupt the user's prompt.
		$is_completions = $runner && [ 'cli', 'completions' ] === array_slice( (array) $runner->arguments, 0, 2 );

		// Honor the operator's own `--quiet` (and global/system `quiet`), while
		// ignoring `quiet` from the project config so it cannot silence itself.
		$is_quiet = $runner && $runner->is_trusted_quiet();

		// Avoid repeating the warning in child WP-CLI processes (e.g. alias groups
		// or WP_CLI::runcommand()) for the exact same configuration snapshot.
		$propagated_warnings = load_propagated_trust_hashes( 'WP_CLI_TRUST_PROJECT_CONFIG_WARNED' );
		$already_warned      = '' !== $current_hash
			&& isset( $propagated_warnings[ $trust_key_hash ] )
			&& hash_equals( $propagated_warnings[ $trust_key_hash ], $current_hash );

		if ( $is_completions || $is_quiet || $already_warned ) {
			// Record the snapshot when silenced by --quiet or completions as well,
			// since alias-group subprocesses strip --quiet from runtime config.
			if ( ! $already_warned && '' !== $current_hash ) {
				propagate_project_config_trust_hash( 'WP_CLI_TRUST_PROJECT_CONFIG_WARNED', $trust_key, $current_hash );
			}
			return false;
		}

		$directive_list = '';
		foreach ( $directives as $directive ) {
			$directive_list .= "\n  - " . addcslashes( trim( (string) $directive ), "\0..\37\177..\377" );
		}
		$how_to_trust = 'Run interactively to confirm, or pass --trust-project-config[=<path>], '
			. 'set WP_CLI_TRUST_PROJECT_CONFIG=<true|path>, or list the path under '
			. "'trust-project-config' in the global config file to trust it. "
			. 'This warning will become an error in WP-CLI 4.0.0.';

		if ( $hash_mismatch ) {
			\WP_CLI::warning(
				sprintf(
					"Project configuration file '%s' has been modified since it was trusted. It contains directive(s) that require trust:%s\n%s",
					$safe_config_path,
					$directive_list,
					$how_to_trust
				)
			);
		} else {
			\WP_CLI::warning(
				sprintf(
					"Untrusted project configuration file '%s' contains directive(s) that require trust:%s\n%s",
					$safe_config_path,
					$directive_list,
					$how_to_trust
				)
			);
		}

		if ( '' !== $current_hash ) {
			propagate_project_config_trust_hash( 'WP_CLI_TRUST_PROJECT_CONFIG_WARNED', $trust_key, $current_hash );
		}

		return false;
	}

	$answer = prompt_project_config_trust( $safe_config_path, $directives, $hash_mismatch );

	if ( 'a' === $answer || 'y' === $answer ) {
		if ( '' !== $current_hash ) {
			$disk_hash = hash_project_config_files( $config_files );
			if ( '' === $disk_hash || ! hash_equals( $current_hash, $disk_hash ) ) {
				\WP_CLI::error(
					sprintf(
						"Project configuration file '%s' changed while waiting for confirmation. Re-run the command to review the updated configuration.",
						$safe_config_path
					)
				);
			}
		}

		if ( 'a' === $answer ) {
			if ( ! save_path_to_global_trust_config( $project_config_path, $config_files, $current_hash ) ) {
				\WP_CLI::warning( 'Could not save persistent trust approval; allowing this project configuration for the current run only.' );
			}
		}

		// Commands launched through WP_CLI::runcommand() read the same project
		// config, so pass the approval on bound to the reviewed snapshot hash
		// instead of asking again (or trusting a modified file).
		if ( '' !== $current_hash ) {
			propagate_project_config_trust_approval( $trust_key, $current_hash );
		}

		return true;
	}

	\WP_CLI::error( sprintf( "Execution of directives from project config '%s' aborted by user.", $safe_config_path ) );
}

/**
 * Save a project configuration and its content hash to the trust store.
 *
 * Writes go through an exclusive temporary file in the same directory and an
 * atomic rename so concurrent readers or an interrupted write cannot observe a
 * truncated store. An existing unreadable or corrupt store is left untouched.
 *
 * @param string             $path          Path to the project config file.
 * @param array<int, string> $config_files  Optional. Files that make up the project configuration,
 *                                          in load order. Defaults to the project config file alone.
 * @param string|null        $expected_hash Optional. Snapshot hash that the user reviewed. When
 *                                          provided, the files on disk must still match it and
 *                                          only this hash is ever persisted.
 * @return bool True if the approval was saved, false otherwise.
 */
function save_path_to_global_trust_config( $path, array $config_files = [], $expected_hash = null ) {
	$trust_key      = normalise_trust_path( $path );
	$config_files   = [] === $config_files ? [ $path ] : $config_files;
	$safe_trust_key = addcslashes( $trust_key, "\0..\37\177..\377" );

	if ( null !== $expected_hash ) {
		$expected_hash = (string) $expected_hash;
		if ( '' === $expected_hash ) {
			\WP_CLI::warning( sprintf( "Could not hash project configuration '%s', not adding it to the trusted project configurations.", $safe_trust_key ) );
			return false;
		}
		$disk_hash = hash_project_config_files( $config_files );
		if ( '' === $disk_hash || ! hash_equals( $expected_hash, $disk_hash ) ) {
			\WP_CLI::warning( sprintf( "Project configuration '%s' changed before it could be saved, not adding it to the trusted project configurations.", $safe_trust_key ) );
			return false;
		}
		$hash = $expected_hash;
	} else {
		$hash = hash_project_config_files( $config_files );
		if ( '' === $hash ) {
			\WP_CLI::warning( sprintf( "Could not hash project configuration '%s', not adding it to the trusted project configurations.", $safe_trust_key ) );
			return false;
		}
	}

	$file_path = get_trusted_configs_file_path();
	if ( ! $file_path ) {
		\WP_CLI::warning( 'Could not determine directory to save trusted configuration.' );
		return false;
	}

	// Only tighten the permissions of a directory this feature creates itself. The
	// global config directory can be shared (e.g. through WP_CLI_CONFIG_PATH), and
	// locking it down would lock other users out.
	$dir_path = dirname( $file_path );
	if ( ! is_dir( $dir_path ) ) {
		if ( @mkdir( $dir_path, 0700, true ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@chmod( $dir_path, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} elseif ( ! is_dir( $dir_path ) ) {
			\WP_CLI::warning( sprintf( 'Could not create directory: %s.', $dir_path ) );
			return false;
		}
	}

	if ( ! is_windows() ) {
		clearstatcache( true, $dir_path );
		if ( is_link( $dir_path ) && function_exists( 'posix_geteuid' ) ) {
			$dir_lstat = @lstat( $dir_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$euid      = posix_geteuid();
			if ( false === $dir_lstat || ( 0 !== $dir_lstat['uid'] && $euid !== $dir_lstat['uid'] ) ) {
				\WP_CLI::warning( sprintf( 'Trusted configuration directory %s has unsafe ownership or permissions, not saving trusted configuration.', $dir_path ) );
				return false;
			}
		}
		$dir_stat = @stat( $dir_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $dir_stat || ! is_trusted_configs_dir_stat_safe( $dir_stat ) ) {
			\WP_CLI::warning( sprintf( 'Trusted configuration directory %s has unsafe ownership or permissions, not saving trusted configuration.', $dir_path ) );
			return false;
		}
	}

	// Never write without holding the lock: a concurrent writer would otherwise
	// lose entries.
	$lock_file = $file_path . '.lock';
	clearstatcache( true, $lock_file );
	if ( is_link( $lock_file ) ) {
		\WP_CLI::warning( sprintf( 'Lock file %s is a symlink, not saving trusted configuration.', $lock_file ) );
		return false;
	}

	$lock_fp      = false;
	$lock_lstat   = false;
	$lock_created = false;

	if ( ! file_exists( $lock_file ) ) {
		// Create exclusively with 0600 permissions so a racing symlink cannot be
		// followed and concurrent writers never observe a group-/world-writable mode.
		$old_umask = umask( 0177 );
		try {
			$lock_fp = @fopen( $lock_file, 'x+b' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} finally {
			umask( $old_umask );
		}
		if ( false !== $lock_fp ) {
			$lock_created = true;
			@chmod( $lock_file, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	if ( false === $lock_fp ) {
		clearstatcache( true, $lock_file );
		if ( is_link( $lock_file ) ) {
			\WP_CLI::warning( sprintf( 'Lock file %s is a symlink, not saving trusted configuration.', $lock_file ) );
			return false;
		}
		if ( ! is_windows() ) {
			$lock_lstat = @lstat( $lock_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $lock_lstat || ! is_trusted_configs_stat_safe( $lock_lstat ) ) {
				\WP_CLI::warning(
					sprintf(
						'Lock file %s has unsafe ownership or permissions, not saving trusted configuration. Verify its ownership and, if expected, restrict its permissions with `chmod 600 %s`.',
						$lock_file,
						escapeshellarg( $lock_file )
					)
				);
				return false;
			}
		}
		$lock_fp = @fopen( $lock_file, 'r+b' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $lock_fp ) {
			\WP_CLI::warning( sprintf( 'Could not open lock file %s, not saving trusted configuration.', $lock_file ) );
			return false;
		}
	}

	if ( ! is_windows() ) {
		clearstatcache( true, $lock_file );
		if ( $lock_created ) {
			$lock_lstat = @lstat( $lock_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$lock_fstat = fstat( $lock_fp );
		if ( false === $lock_lstat
			|| false === $lock_fstat
			|| $lock_fstat['dev'] !== $lock_lstat['dev']
			|| $lock_fstat['ino'] !== $lock_lstat['ino']
			|| ! is_trusted_configs_stat_safe( $lock_fstat )
		) {
			fclose( $lock_fp );
			\WP_CLI::warning(
				sprintf(
					'Lock file %s has unsafe ownership or permissions, not saving trusted configuration. Verify its ownership and, if expected, restrict its permissions with `chmod 600 %s`.',
					$lock_file,
					escapeshellarg( $lock_file )
				)
			);
			return false;
		}
	}

	if ( ! acquire_trusted_configs_lock( $lock_fp ) ) {
		fclose( $lock_fp );
		\WP_CLI::warning( sprintf( 'Could not lock %s, not saving trusted configuration.', $lock_file ) );
		return false;
	}

	try {
		if ( null !== $expected_hash ) {
			$disk_hash = hash_project_config_files( $config_files );
			if ( '' === $disk_hash || ! hash_equals( $expected_hash, $disk_hash ) ) {
				\WP_CLI::warning( sprintf( "Project configuration '%s' changed before it could be saved, not adding it to the trusted project configurations.", $safe_trust_key ) );
				return false;
			}
		}

		$trusted_configs = [];
		if ( file_exists( $file_path ) || is_link( $file_path ) ) {
			$existing = read_trusted_configs_file( $file_path );
			if ( false === $existing ) {
				\WP_CLI::warning( sprintf( 'Trusted configuration file %s is unreadable or has unsafe ownership or permissions, not overwriting it.', $file_path ) );
				return false;
			}
			if ( '' !== trim( $existing ) ) {
				$decoded = json_decode( $existing, true );
				if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
					\WP_CLI::warning( sprintf( 'Trusted configuration file %s contains invalid JSON, not overwriting it.', $file_path ) );
					return false;
				}
				foreach ( $decoded as $config_path => $stored_hash ) {
					if ( is_string( $config_path ) && is_string( $stored_hash ) ) {
						$trusted_configs[ $config_path ] = $stored_hash;
					}
				}
			}
		}

		$trusted_configs[ $trust_key ] = $hash;
		$json_content                  = json_encode( $trusted_configs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		// Never truncate the existing trust store because the new content could not be encoded.
		if ( false === $json_content ) {
			\WP_CLI::warning( sprintf( 'Failed to encode trusted configuration file: %s.', $file_path ) );
			return false;
		}

		$json_content .= "\n";

		try {
			$suffix = bin2hex( random_bytes( 8 ) );
		} catch ( Exception $e ) {
			\WP_CLI::warning( sprintf( 'Failed to create temporary trusted configuration file in %s.', $dir_path ) );
			return false;
		}

		$tmp_path  = $file_path . '.tmp.' . $suffix;
		$old_umask = umask( 0177 );
		try {
			$tmp_fp = @fopen( $tmp_path, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} finally {
			umask( $old_umask );
		}
		if ( false === $tmp_fp ) {
			\WP_CLI::warning( sprintf( 'Failed to write trusted configuration file: %s.', $file_path ) );
			return false;
		}

		@chmod( $tmp_path, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$written = fwrite( $tmp_fp, $json_content );
		$flushed = fflush( $tmp_fp );
		$closed  = fclose( $tmp_fp );

		if ( strlen( $json_content ) !== $written || ! $flushed || ! $closed || ! @rename( $tmp_path, $file_path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $tmp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			\WP_CLI::warning( sprintf( 'Failed to write trusted configuration file: %s.', $file_path ) );
			return false;
		}

		$message = sprintf( "Added '%s' to trusted project configurations.", $safe_trust_key );

		// The trust prompt runs before the logger is initialized, so fall back to STDERR.
		if ( null === \WP_CLI::get_logger() ) {
			fwrite( STDERR, 'Success: ' . $message . "\n" );
		} else {
			\WP_CLI::success( $message );
		}

		return true;
	} finally {
		flock( $lock_fp, LOCK_UN );
		fclose( $lock_fp );
	}
}
