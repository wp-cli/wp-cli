<?php

namespace WP_CLI;

use WP_CLI;
use WP_CLI\Dispatcher\CompositeCommand;
use WP_Error;

/**
 * Performs the execution of a command.
 *
 * @property-read string         $system_config_path
 * @property-read string         $global_config_path
 * @property-read string         $project_config_path
 * @property-read GlobalConfig   $config
 * @property-read array<string, mixed> $extra_config
 * @property-read ContextManager $context_manager
 * @property-read string|null    $alias
 * @property-read array<string, mixed> $aliases
 * @property-read array<string, mixed> $raw_aliases
 * @property-read array<int, string> $arguments
 * @property-read array<string, mixed> $assoc_args
 * @property-read array<string, mixed> $runtime_config
 * @property-read bool           $colorize
 * @property-read array<string, array<int, array<string>>> $early_invoke
 * @property-read string         $system_config_path_debug
 * @property-read string         $global_config_path_debug
 * @property-read string         $project_config_path_debug
 * @property-read array<string, array<int, string>> $required_files
 *
 * @phpstan-import-type GlobalConfig from \WP_CLI
 *
 * @package WP_CLI
 */
class Runner {

	/**
	 * List of byte-order marks (BOMs) to detect.
	 *
	 * @var array<string, string>
	 */
	const BYTE_ORDER_MARKS = [
		'UTF-8'       => "\xEF\xBB\xBF",
		'UTF-16 (BE)' => "\xFE\xFF",
		'UTF-16 (LE)' => "\xFF\xFE",
	];

	/**
	 * Path to the system-wide configuration file.
	 *
	 * @var string|false
	 */
	private $system_config_path;

	/**
	 * Path to the global configuration file.
	 *
	 * @var string|false
	 */
	private $global_config_path;

	/**
	 * Path to the project-specific configuration file.
	 *
	 * @var string|false
	 */
	private $project_config_path;

	/** @var array<string, mixed> */
	private $config = [
		'disabled_commands' => [],
	];
	/** @var array<string, mixed> */
	private $extra_config;

	/**
	 * Context manager instance.
	 *
	 * @var ContextManager
	 */
	private $context_manager;

	/** @var string|null */
	private $alias;

	/** @var array<string, mixed> */
	private $aliases = [];

	/**
	 * Raw aliases configuration.
	 *
	 * @var array<string, mixed>
	 */
	private $raw_aliases;

	/** @var array<string> */
	private $arguments = [];
	/** @var array<string, mixed> */
	private $assoc_args = [];
	/** @var array<string, mixed> */
	private $runtime_config;

	/**
	 * The `ssh-binary` value from the config files, captured before runtime
	 * arguments and alias config are merged on top of it.
	 *
	 * @var mixed
	 */
	private $file_ssh_binary;

	/**
	 * Whether or not to colorize output.
	 *
	 * @var bool
	 */
	private $colorize = false;

	/** @var array<string, array<int, array<string>>> */
	private $early_invoke = [];

	/**
	 * Debug message for system configuration path.
	 *
	 * @var string
	 */
	private $system_config_path_debug;

	/**
	 * Debug message for global configuration path.
	 *
	 * @var string
	 */
	private $global_config_path_debug;

	/**
	 * Debug message for project configuration path.
	 *
	 * @var string
	 */
	private $project_config_path_debug;

	/**
	 * List of required files.
	 *
	 * @var array<string, array<int, string>>
	 */
	private $required_files;

	/**
	 * List of exec commands.
	 *
	 * @var array<string, array<int, string>>
	 */
	private $exec_commands = [
		'system'  => [],
		'global'  => [],
		'project' => [],
		'runtime' => [],
	];

	/**
	 * Values of the `trust-project-config` setting, keyed by the configuration
	 * file that defines them, in order of precedence.
	 *
	 * Snapshotted before the project configuration is merged so that a project
	 * configuration file cannot grant itself trust.
	 *
	 * @var array{global: array<int, mixed>, system: array<int, mixed>}
	 */
	private $trust_config_sources = [
		'global' => [],
		'system' => [],
	];

	/**
	 * Whether `quiet` is enabled in the system or global configuration file.
	 *
	 * Snapshotted before the project configuration is merged so that a project
	 * configuration file cannot silence its own trust warning.
	 *
	 * @var bool
	 */
	private $trusted_quiet = false;

	/**
	 * Configuration files that make up the project configuration, in load order.
	 *
	 * Contains the project configuration file itself and every file it pulls in
	 * through `_: inherit`.
	 *
	 * @var array<int, string>
	 */
	private $project_config_files = [];

	/**
	 * Whether WordPress is currently being loaded by load_wordpress().
	 *
	 * @var bool
	 */
	private $is_loading_wordpress = false;

	/**
	 * Most recent redirect intercepted while WordPress was loading.
	 *
	 * @var array{location: string, source: string|null}|null
	 */
	private $bootstrap_redirect;

	/**
	 * @param string $key
	 * @return mixed
	 */
	public function __get( $key ) {
		if ( '_' === $key[0] ) {
			return null;
		}

		return $this->$key;
	}

	/**
	 * @param ContextManager $context_manager
	 * @return void
	 */
	public function register_context_manager( ContextManager $context_manager ) {
		$this->context_manager = $context_manager;
	}

	/**
	 * Register a command for early invocation, generally before WordPress loads.
	 *
	 * @param string                                          $when Named execution hook
	 * @param Dispatcher\Subcommand|Dispatcher\CompositeCommand $command
	 * @return void
	 */
	public function register_early_invoke( $when, $command ) {
		$cmd_path     = array_slice( Dispatcher\get_path( $command ), 1 );
		$command_name = implode( ' ', $cmd_path );
		WP_CLI::debug( "Attaching command '{$command_name}' to hook {$when}", 'bootstrap' );
		$this->early_invoke[ $when ][] = $cmd_path;
		if ( method_exists( $command, 'get_alias' ) && $command->get_alias() ) {
			array_pop( $cmd_path );
			$cmd_path[] = $command->get_alias();
			$alias_name = implode( ' ', $cmd_path );
			WP_CLI::debug( "Attaching command alias '{$alias_name}' to hook {$when}", 'bootstrap' );
			$this->early_invoke[ $when ][] = $cmd_path;
		}
	}

	/**
	 * Perform the early invocation of a command.
	 *
	 * @param string $when Named execution hook
	 *
	 * @phpstan-impure
	 */
	private function do_early_invoke( $when ): void {
		WP_CLI::debug( "Executing hook: {$when}", 'hooks' );

		// Lazily registered commands only attach their @when hook once they are
		// materialized, which finding the command to run takes care of.

		// Search the value of @when from the command method.
		// Use 'none' for autocorrect to avoid suggesting wrong alternatives
		// for commands that may be registered later (e.g., via after_wp_load).
		// WordPress only loads with readable core files and a wp-config.php; without
		// them, no more commands get registered.
		$wp_will_load = $this->wp_exists() && $this->wp_is_readable() && Utils\locate_wp_config();
		$autocorrect  = $wp_will_load ? 'none' : $this->get_autocorrect_mode();
		$real_when    = '';
		$r            = $this->find_command_to_run( $this->arguments, $autocorrect );
		if ( is_array( $r ) ) {
			list( , , $cmd_path ) = $r;

			foreach ( $this->early_invoke as $_when => $_path ) {
				foreach ( $_path as $cmd ) {
					if ( $cmd === $cmd_path ) {
						$real_when = $_when;
					}
				}
			}
		}

		if ( ! isset( $this->early_invoke[ $when ] ) ) {
			return;
		}

		/** @var array<array<string>> $invoke_cmds */
		$invoke_cmds = (array) $this->early_invoke[ $when ];
		foreach ( (array) $invoke_cmds as $path ) {
			if ( $this->cmd_starts_with( $path ) ) {
				if ( empty( $real_when ) || $real_when === $when ) {
					$this->run_command_and_exit();
				}
			}
		}
	}

	/**
	 * Get the path to the global configuration YAML file.
	 *
	 * @param bool $create_config_file Optional. If a config file doesn't exist,
	 *                                 should it be created? Defaults to false.
	 *
	 * @return string|false
	 */
	public function get_global_config_path( $create_config_file = false ) {
		$wp_cli_config_path = (string) getenv( 'WP_CLI_CONFIG_PATH' );

		if ( $wp_cli_config_path ) {
			$config_path                    = $wp_cli_config_path;
			$this->global_config_path_debug = 'Using global config from WP_CLI_CONFIG_PATH env var: ' . $config_path;
		} else {
			$config_path                    = Path::get_home_dir() . '/.wp-cli/config.yml';
			$this->global_config_path_debug = 'Using default global config: ' . $config_path;
		}

		// If global config doesn't exist create one.
		if ( true === $create_config_file && ! file_exists( $config_path ) ) {
			$this->global_config_path_debug = "Default global config doesn't exist, creating one in {$config_path}";

			$dir = dirname( $config_path );

			if ( ! is_dir( $dir ) ) {
				mkdir( $dir, 0755, true );
			}

			touch( $config_path );

			if ( file_exists( $config_path ) ) {
				WP_CLI::debug( "Default global config does not exist, creating one in $config_path" );
			}
		}

		if ( is_readable( $config_path ) ) {
			return $config_path;
		}

		$this->global_config_path_debug = 'No readable global config found';

		return false;
	}

	/**
	 * Get the path to the system-wide configuration YAML file.
	 *
	 * @return string|false
	 */
	public function get_system_config_path() {
		// Allow override via environment variable
		$env_path = getenv( 'WP_CLI_SYSTEM_SETTINGS_PATH' );
		if ( $env_path ) {
			$config_path                    = $env_path;
			$this->system_config_path_debug = 'Using system config from WP_CLI_SYSTEM_SETTINGS_PATH env var: ' . $config_path;
			if ( is_readable( $config_path ) ) {
				return $config_path;
			}
			$this->system_config_path_debug = 'System config path from WP_CLI_SYSTEM_SETTINGS_PATH not readable: ' . $config_path;
			return false;
		}

		// Determine default path based on OS
		if ( Utils\is_windows() ) {
			// Windows: C:\ProgramData\wp-cli\config.yml
			$program_data = getenv( 'ProgramData' );
			if ( ! $program_data ) {
				$program_data = 'C:' . DIRECTORY_SEPARATOR . 'ProgramData';
			}
			$config_path = $program_data . DIRECTORY_SEPARATOR . 'wp-cli' . DIRECTORY_SEPARATOR . 'config.yml';
		} elseif ( 'Darwin' === PHP_OS ) {
			// macOS: /Library/Application Support/WP-CLI/config.yml
			$config_path = '/Library/Application Support/WP-CLI/config.yml';
		} else {
			// Linux and others: /etc/wp-cli/config.yml
			$config_path = '/etc/wp-cli/config.yml';
		}

		if ( ! Utils\is_path_within_open_basedir( $config_path ) ) {
			$this->system_config_path_debug = 'System config path outside open_basedir, skipping: ' . $config_path;
			return false;
		}

		if ( is_readable( $config_path ) ) {
			$this->system_config_path_debug = 'Using system config: ' . $config_path;
			return $config_path;
		}

		$this->system_config_path_debug = 'No readable system config found';

		return false;
	}

	/**
	 * Get the path to the project-specific configuration
	 * YAML file.
	 * wp-cli.local.yml takes priority over wp-cli.yml.
	 *
	 * @return string|false
	 */
	public function get_project_config_path() {
		$config_files = [
			'wp-cli.local.yml',
			'wp-cli.yml',
		];

		// Stop looking upward when we find we have emerged from a subdirectory
		// installation into a parent installation
		$project_config_path = Utils\find_file_upward(
			$config_files,
			(string) getcwd(),
			static function ( $dir ) {
				static $wp_load_count = 0;
				$wp_load_path         = $dir . DIRECTORY_SEPARATOR . 'wp-load.php';
				if ( file_exists( $wp_load_path ) ) {
					++$wp_load_count;
				}
				return $wp_load_count > 1;
			}
		);

		if ( null === $project_config_path ) {
			$this->project_config_path_debug = 'No project config found';
			return false;
		}

		$this->project_config_path_debug = 'Using project config: ' . $project_config_path;
		return $project_config_path;
	}

	/**
	 * Get the path to the packages directory
	 *
	 * @return string
	 */
	public function get_packages_dir_path() {
		$packages_dir = (string) Utils\get_env_or_config( 'WP_CLI_PACKAGES_DIR' );
		if ( $packages_dir ) {
			$packages_dir = Path::expand_tilde( $packages_dir );
			if ( ! Path::is_absolute( $packages_dir ) ) {
				$cwd = getcwd();
				if ( $cwd ) {
					$packages_dir = $cwd . '/' . $packages_dir;
				}
			}
			$packages_dir = Path::trailingslashit( $packages_dir );
		} else {
			$packages_dir = Path::get_home_dir() . '/.wp-cli/packages/';
		}

		return Path::normalize( $packages_dir );
	}

	/**
	 * Attempts to find the path to the WP installation inside index.php
	 *
	 * @param string $index_path
	 * @return string|false
	 */
	private static function extract_subdir_path( $index_path ) {
		$index_code = (string) file_get_contents( $index_path );

		if ( ! preg_match( '|^\s*require\s*\(?\s*(.+?)/wp-blog-header\.php([\'"])|m', $index_code, $matches ) ) {
			return false;
		}

		$wp_path_src = $matches[1] . $matches[2];
		$wp_path_src = Path::replace_path_consts( $wp_path_src, $index_path );

		$wp_path = self::safe_parse_path( $wp_path_src );
		if ( false === $wp_path ) {
			return false;
		}

		if ( ! Path::is_absolute( $wp_path ) ) {
			$wp_path = dirname( $index_path ) . "/$wp_path";
		}

		return $wp_path;
	}

	/**
	 * Safely evaluate a simple PHP path expression without using eval().
	 *
	 * Supports single/double-quoted string literals, dirname() calls
	 * (including nested), and string concatenation with '.'. Returns false
	 * for any expression that does not match these safe patterns.
	 *
	 * @param string $expression PHP path expression to parse.
	 * @return string|false Resolved path string, or false on failure.
	 */
	private static function safe_parse_path( $expression ) {
		$expression = trim( $expression );
		$pos        = 0;
		$result     = self::parse_concat_expr( $expression, $pos );

		if ( false === $result ) {
			return false;
		}

		// Skip any trailing whitespace and ensure nothing remains unparsed.
		$len = strlen( $expression );
		while ( $pos < $len && ctype_space( $expression[ $pos ] ) ) {
			++$pos;
		}

		if ( $pos < $len ) {
			return false;
		}

		return $result;
	}

	/**
	 * Parse a concatenation expression: term ( '.' term )*
	 *
	 * @param string $expr The full expression string.
	 * @param int    &$pos Current offset, advanced as tokens are consumed.
	 * @return string|false
	 */
	private static function parse_concat_expr( $expr, &$pos ) {
		$result = self::parse_path_term( $expr, $pos );
		if ( false === $result ) {
			return false;
		}

		$len = strlen( $expr );
		while ( $pos < $len ) {
			// Skip whitespace.
			while ( $pos < $len && ctype_space( $expr[ $pos ] ) ) {
				++$pos;
			}
			if ( $pos >= $len || '.' !== $expr[ $pos ] ) {
				break;
			}
			++$pos; // Consume '.'.

			// Skip whitespace.
			while ( $pos < $len && ctype_space( $expr[ $pos ] ) ) {
				++$pos;
			}

			$next = self::parse_path_term( $expr, $pos );
			if ( false === $next ) {
				return false;
			}
			$result .= $next;
		}

		return $result;
	}

	/**
	 * Parse a single path term: dirname( expr[, levels] ) or a quoted string literal.
	 *
	 * @param string $expr The full expression string.
	 * @param int    &$pos Current offset, advanced as tokens are consumed.
	 * @return string|false
	 */
	private static function parse_path_term( $expr, &$pos ) {
		$len = strlen( $expr );

		// Skip leading whitespace.
		while ( $pos < $len && ctype_space( $expr[ $pos ] ) ) {
			++$pos;
		}

		if ( $pos >= $len ) {
			return false;
		}

		// Match dirname(...) — case-insensitive to mirror PHP semantics.
		if ( 0 === strncasecmp( substr( $expr, $pos, 7 ), 'dirname', 7 ) ) {
			$save_pos = $pos;
			$pos     += 7;

			while ( $pos < $len && ctype_space( $expr[ $pos ] ) ) {
				++$pos;
			}
			if ( $pos >= $len || '(' !== $expr[ $pos ] ) {
				$pos = $save_pos;
				return false;
			}
			++$pos; // Consume '('.

			$inner = self::parse_concat_expr( $expr, $pos );
			if ( false === $inner ) {
				$pos = $save_pos;
				return false;
			}

			// Optional second argument: the number of parent directories to go up.
			$levels = 1;
			if ( preg_match( '/\G\s*,\s*([1-9]\d*)/', $expr, $matches, 0, $pos ) ) {
				$levels = max( 1, (int) $matches[1] );
				$pos   += strlen( $matches[0] );
			}

			while ( $pos < $len && ctype_space( $expr[ $pos ] ) ) {
				++$pos;
			}
			if ( $pos >= $len || ')' !== $expr[ $pos ] ) {
				$pos = $save_pos;
				return false;
			}
			++$pos; // Consume ')'.

			return dirname( $inner, $levels );
		}

		// Match a quoted string literal.
		return self::parse_path_string( $expr, $pos );
	}

	/**
	 * Parse a single- or double-quoted PHP string literal.
	 *
	 * Handles the escape sequences recognised by PHP for each quote style.
	 *
	 * @param string $expr The full expression string.
	 * @param int    &$pos Current offset, advanced past the closing quote.
	 * @return string|false String value, or false if not a valid literal.
	 */
	private static function parse_path_string( $expr, &$pos ) {
		$len = strlen( $expr );
		if ( $pos >= $len ) {
			return false;
		}

		$quote = $expr[ $pos ];
		if ( "'" !== $quote && '"' !== $quote ) {
			return false;
		}

		$save_pos = $pos;
		++$pos; // Consume opening quote.
		$result = '';

		while ( $pos < $len ) {
			$ch = $expr[ $pos ];

			if ( $ch === $quote ) {
				++$pos; // Consume closing quote.
				return $result;
			}

			if ( '\\' === $ch && ( $pos + 1 ) < $len ) {
				$next = $expr[ $pos + 1 ];
				$pos += 2;

				if ( "'" === $quote ) {
					// Single-quoted strings: only \\ and \' are escape sequences.
					if ( '\\' === $next || "'" === $next ) {
						$result .= $next;
					} else {
						$result .= '\\' . $next;
					}
				} else {
					// Double-quoted strings: handle the common escape sequences.
					switch ( $next ) {
						case 'n':
							$result .= "\n";
							break;
						case 'r':
							$result .= "\r";
							break;
						case 't':
							$result .= "\t";
							break;
						case '"':
						case '\\':
						case '$':
							$result .= $next;
							break;
						default:
							$result .= '\\' . $next;
							break;
					}
				}
				continue;
			}

			if ( '"' === $quote && '$' === $ch ) {
				// Unescaped $ in double-quoted strings may start variable interpolation,
				// which this parser does not support. Reject the expression rather than
				// treating it as a literal path fragment.
				$pos = $save_pos;
				return false;
			}

			$result .= $ch;
			++$pos;
		}

		// Unterminated string literal.
		$pos = $save_pos;
		return false;
	}

	/**
	 * Find the directory that contains the WordPress files.
	 * Defaults to the current working dir.
	 *
	 * @return string An absolute path.
	 */
	public function find_wp_root() {
		if ( isset( $this->config['path'] ) &&
			( is_bool( $this->config['path'] ) || empty( $this->config['path'] ) )
		) {
			WP_CLI::error( 'The --path parameter cannot be empty when provided.' );
		}

		if ( ! empty( $this->config['path'] ) ) {
			/**
			 * @var string $path
			 */
			$path = $this->config['path'];

			$path = Path::expand_tilde( $path );

			if ( ! Path::is_absolute( $path ) ) {
				$path = getcwd() . '/' . $path;
			}

			return Path::normalize( $path );
		}

		if ( $this->cmd_starts_with( [ 'core', 'download' ] ) ) {
			return (string) getcwd();
		}

		$dir = (string) getcwd();

		while ( Utils\is_path_within_open_basedir( $dir ) && is_readable( $dir ) ) {
			if ( file_exists( "$dir/wp-load.php" ) ) {
				return $dir;
			}

			if ( file_exists( "$dir/index.php" ) ) {
				$path = self::extract_subdir_path( "$dir/index.php" );
				if ( ! empty( $path ) ) {
					return $path;
				}
			}

			$parent_dir = dirname( $dir );
			if ( empty( $parent_dir ) || $parent_dir === $dir ) {
				break;
			}
			$dir = $parent_dir;
		}

		return (string) getcwd();
	}

	/**
	 * Set WordPress root as a given path.
	 *
	 * @param string $path
	 * @return void
	 */
	private static function set_wp_root( $path ) {
		if ( ! defined( 'ABSPATH' ) ) {
			$normalized = Path::normalize( Path::trailingslashit( $path ) );
			// Adjust Windows-style paths starting with drive letter + forward slash (C:/) so that
			// WordPress core's path_is_absolute() recognizes them as absolute on Windows.
			if ( preg_match( '#^[A-Z]:/#i', $normalized ) ) {
				$normalized = preg_replace( '#^([A-Z]):/#i', '$1:\\\\', $normalized );
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Declaring a WP native constant.
			define( 'ABSPATH', $normalized );
		} elseif ( ! is_null( $path ) ) {
			WP_CLI::error_multi_line(
				[
					'The --path parameter cannot be used when ABSPATH is already defined elsewhere',
					'ABSPATH is defined as: "' . ABSPATH . '"',
				]
			);
		}
		WP_CLI::debug( 'ABSPATH defined: ' . ABSPATH, 'bootstrap' );

		$_SERVER['DOCUMENT_ROOT'] = realpath( $path );
	}

	/**
	 * Guess which URL context WP-CLI has been invoked under.
	 *
	 * @param array<string, mixed> $assoc_args
	 * @return string|false
	 */
	private static function guess_url( $assoc_args ) {
		if ( isset( $assoc_args['blog'] ) ) {
			$assoc_args['url'] = $assoc_args['blog'];
		}

		if ( isset( $assoc_args['url'] ) ) {
			$url = $assoc_args['url'];

			if ( true === $url ) {
				WP_CLI::warning( 'The --url parameter expects a value.' );
				return false;
			} elseif ( is_string( $url ) && ! Utils\parse_url( $url, PHP_URL_HOST ) ) {
				WP_CLI::warning( "The --url parameter value '{$url}' is not valid. Check for typos in the protocol, e.g. 'http://' not 'http:/'." );
				return false;
			}

			return is_string( $url ) ? $url : false;
		}

		return false;
	}

	/**
	 * Checks if the arguments passed to the WP-CLI binary start with the specified prefix.
	 *
	 * @param array<int, string> $prefix An array of strings specifying the expected start of the arguments passed to the WP-CLI binary.
	 *                                   For example, `['user', 'list']` checks if the arguments passed to the WP-CLI binary start with `user list`.
	 *
	 * @return bool `true` if the arguments passed to the WP-CLI binary start with the specified prefix, `false` otherwise.
	 */
	private function cmd_starts_with( $prefix ): bool {
		return array_slice( (array) $this->arguments, 0, count( $prefix ) ) === $prefix;
	}

	/**
	 * Append the hint for an unregistered command to an error message.
	 *
	 * @param string $error   Error message stating that the command is unavailable.
	 * @param string $command Full name of the command that was not found.
	 * @return string Error message, with the hint appended if there is one.
	 */
	private function add_command_hint( $error, $command ) {
		$hint = CommandHints::get_hint( $command );

		if ( '' === $hint ) {
			return $error;
		}

		return $error . PHP_EOL . $hint;
	}

	/**
	 * Determine the autocorrect mode to use for mistyped commands.
	 *
	 * Reads `WP_CLI_AUTOCORRECT` from the environment or config file:
	 * - `'auto'` or truthy (`1`, `true`, `yes`, `on`): run the suggestion automatically.
	 * - `'confirm'` or `'prompt'`: prompt interactively even without a terminal.
	 * - `'none'` or falsy (`0`, `false`, `no`, `off`): never prompt; fail with an error.
	 * - Unset or empty: prompt only when running interactively (TTY on STDIN and STDOUT),
	 *   otherwise fail with an error so scripted and automated runs match pre-3.0 behavior.
	 *
	 * @param bool|null $is_interactive Optional. Override terminal interactivity check.
	 *                                  Defaults to Utils\is_interactive() when null.
	 * @return 'none'|'confirm'|'auto'
	 */
	public function get_autocorrect_mode( ?bool $is_interactive = null ) {
		$autocorrect = getenv( 'WP_CLI_AUTOCORRECT' );

		if ( false === $autocorrect
			&& isset( $this->extra_config['env'] )
			&& is_array( $this->extra_config['env'] )
			&& array_key_exists( 'WP_CLI_AUTOCORRECT', $this->extra_config['env'] )
		) {
			$config_value = $this->extra_config['env']['WP_CLI_AUTOCORRECT'];
			if ( false === $config_value ) {
				return 'none';
			}
			$autocorrect = (string) $config_value;
		}

		$normalized = false === $autocorrect ? '' : strtolower( trim( $autocorrect ) );

		if ( '' === $normalized ) {
			if ( null === $is_interactive ) {
				$is_interactive = Utils\is_interactive();
			}

			return $is_interactive ? 'confirm' : 'none';
		}

		if ( in_array( $normalized, [ 'confirm', 'prompt' ], true ) ) {
			return 'confirm';
		}

		if ( in_array( $normalized, [ 'none', '0', 'false', 'no', 'off' ], true ) ) {
			return 'none';
		}

		return 'auto';
	}

	/**
	 * Ask whether to run the suggested command instead of a mistyped one.
	 *
	 * Works like WP_CLI::confirm(), except when STDIN ends before an answer
	 * (for example Ctrl-D in a terminal, or EOF when prompting is forced):
	 * nobody declined, the command that was asked for did not run, so the run
	 * halts with exit code 1.
	 *
	 * @param string $question Question to display.
	 * @return void
	 */
	private function confirm_suggestion( $question ) {
		fwrite( STDOUT, $question . ' [y/n] ' );

		$answer = fgets( STDIN );

		if ( false === $answer ) {
			WP_CLI::halt( 1 );
		}

		if ( 'y' !== strtolower( trim( $answer ) ) ) {
			WP_CLI::halt( 0 );
		}
	}

	/**
	 * Given positional arguments, find the command to execute.
	 *
	 * @param array<int, string> $args
	 * @param string             $autocorrect Whether to autocorrect commands based on suggestions.
	 * @return array{0: CompositeCommand|\WP_CLI\Dispatcher\Subcommand, 1: array<int, string>, 2: array<int, string>}|string Command, args, and path on success; error message on failure
	 *
	 * @phpstan-param 'none'|'confirm'|'auto' $autocorrect
	 */
	public function find_command_to_run( $args, $autocorrect = 'none' ) {
		$command = WP_CLI::get_root_command();

		/**
		 * Action triggered before WP-CLI attempts to find the command to run.
		 *
		 * Callbacks receive the positional arguments the command is looked up from, for
		 * example `[ 'help', 'post' ]` or, while `wp help post` finds its topic, `[ 'post' ]`.
		 * This lets commands that are expensive to register be added only when needed.
		 * The action can fire more than once per run, including before WordPress is loaded.
		 * Return values are ignored, so every callback receives the same arguments.
		 *
		 * @param array<int, string> $args Positional arguments.
		 */
		WP_CLI::do_hook( 'find_command_to_run_pre', $args );

		$cmd_path = [];

		while ( ! empty( $args ) && $command->can_have_subcommands() ) {
			$cmd_path[] = $args[0];
			$full_name  = implode( ' ', $cmd_path );

			$subcommand = $command->find_subcommand( $args );

			if ( ! $subcommand ) {
				if ( count( $cmd_path ) > 1 ) {
					$child       = array_pop( $cmd_path );
					$parent_name = implode( ' ', $cmd_path );
					$suggestion  = $this->get_subcommand_suggestion( $child, $command );

					if ( 'network' === $parent_name && 'option' === $child ) {
						$suggestion = 'meta';
					}

					$error = sprintf(
						"'%s' is not a registered subcommand of '%s'. See 'wp help %s' for available subcommands.",
						$child,
						$parent_name,
						$parent_name
					);

					if ( ! empty( $suggestion ) ) {
						$suggestion_text = "Did you mean '{$suggestion}'?";

						if ( 'none' !== $autocorrect ) {
							$suggested_command_to_run = $this->find_command_to_run( array_merge( explode( ' ', "$parent_name $suggestion" ), $args ) );

							if ( is_array( $suggested_command_to_run ) ) {
								// Override potentially misspelled cmd with the corrected one.
								$this->arguments = array_merge( $suggested_command_to_run[2], $suggested_command_to_run[1] );

								if ( 'auto' === $autocorrect ) {
									return $suggested_command_to_run;
								}

								WP_CLI::warning( $error );
								$this->confirm_suggestion( $suggestion_text );
								return $suggested_command_to_run;
							}
						}

						return $this->add_command_hint( $error . PHP_EOL . $suggestion_text, $full_name );
					}

					return $this->add_command_hint( $error, $full_name );
				}

				$suggestion = $this->get_subcommand_suggestion( $full_name, $command );

				// If the functions are available, it means WordPress is available
				// and has already been loaded.
				if ( function_exists( '\taxonomy_exists' ) ) {
					if ( \taxonomy_exists( $cmd_path[0] ) ) {
						$suggestion = 'wp term <command>';
					} elseif ( \post_type_exists( $cmd_path[0] ) ) {
						$suggestion = "wp post --post_type={$cmd_path[0]} <command>";
					}
				}

				$error = sprintf(
					"'%s' is not a registered wp command. See 'wp help' for available commands.",
					$full_name
				);

				if ( ! empty( $suggestion ) ) {
					$suggestion_text = "Did you mean '{$suggestion}'?";

					if ( 'none' !== $autocorrect ) {
						if ( 'help' === $suggestion ) {
							// This was a typo suggestion for a help command, so find command without 'help'
							// and then prepend 'help' again for the corrected command.
							$suggested_command_to_run = $this->find_command_to_run( $args, 'auto' );
							if ( is_array( $suggested_command_to_run ) ) {
								$this->arguments = array_merge( [ $suggestion ], $args );

								$suggested_command_to_run = $this->find_command_to_run( $this->arguments, 'auto' );
							}
						}

						if ( ! isset( $suggested_command_to_run ) || ! is_array( $suggested_command_to_run ) ) {
							$suggested_command_to_run = $this->find_command_to_run( array_merge( [ $suggestion ], $args ), 'auto' );

							if ( is_array( $suggested_command_to_run ) ) {
								$this->arguments = array_merge( $suggested_command_to_run[2], $suggested_command_to_run[1] );
							}
						}

						if ( ! is_array( $suggested_command_to_run ) ) {
							$suggested_command_to_run = $this->find_command_to_run( [ $suggestion ], 'auto' );

							if ( is_array( $suggested_command_to_run ) ) {
								$this->arguments = array_merge( $suggested_command_to_run[2], $suggested_command_to_run[1] );
							}
						}

						if ( is_array( $suggested_command_to_run ) ) {
							if ( 'auto' === $autocorrect ) {
								return $suggested_command_to_run;
							}

							WP_CLI::warning( $error );
							$this->confirm_suggestion( $suggestion_text );
							return $suggested_command_to_run;
						}
					}

					return $this->add_command_hint( $error . PHP_EOL . $suggestion_text, $full_name );
				}

				return $this->add_command_hint( $error, $full_name );
			}

			if ( $this->is_command_disabled( $subcommand ) ) {
				return sprintf(
					"The '%s' command has been disabled from the config file.",
					$full_name
				);
			}

			$command = $subcommand;
		}

		return [ $command, $args, $cmd_path ];
	}

	/**
	 * Find the WP-CLI command to run given arguments, and invoke it.
	 *
	 * @param array<int, string>   $args        Positional arguments including command name
	 * @param array<string, mixed> $assoc_args  Associative arguments for the command.
	 * @param array<string, mixed> $options     Configuration options for the function.
	 * @return void
	 */
	public function run_command( $args, $assoc_args = [], $options = [] ) {
		/**
		 * Action triggered before running a command.
		 *
		 * @param array $args Positional arguments including command name.
		 * @param array $assoc_args Associative arguments for the command.
		 * @param array $options Configuration options for the function.
		 */
		WP_CLI::do_hook( 'before_run_command', $args, $assoc_args, $options );

		if ( ! empty( $options['back_compat_conversions'] ) ) {
			list( $args, $assoc_args ) = self::back_compat_conversions( $args, $assoc_args );
		}
		$r = $this->find_command_to_run( $args, $this->get_autocorrect_mode() );
		if ( is_string( $r ) ) {
			WP_CLI::error( $r );
		}

		list( $command, $final_args, $cmd_path ) = $r;

		$name = implode( ' ', $cmd_path );

		$extra_args = [];

		if ( isset( $this->extra_config[ $name ] ) ) {
			$extra_args = $this->extra_config[ $name ];
		}

		WP_CLI::debug( 'Running command: ' . $name, 'bootstrap' );
		try {
			$command->invoke( $final_args, $assoc_args, (array) $extra_args );
		} catch ( ExitException $e ) {
			// Re-throw control-flow exceptions so callers can handle exit codes/output.
			throw $e;
		} catch ( \Exception $e ) {
			// Catch exceptions but not Error types, as Error types represent
			// fatal errors that should be handled by ShutdownHandler for
			// helpful plugin/theme skip suggestions.
			// Log them like PHP would, but skip an empty error_log, which the CLI sends to STDERR.
			if ( filter_var( ini_get( 'log_errors' ), FILTER_VALIDATE_BOOLEAN ) && '' !== ini_get( 'error_log' ) ) {
				error_log( 'PHP Fatal error:  Uncaught ' . $e );
			}
			WP_CLI::error( $e );
		}
	}

	/**
	 * Show synopsis if the called command is a composite command
	 *
	 * @return void
	 */
	public function show_synopsis_if_composite_command() {
		$r = $this->find_command_to_run( $this->arguments );
		if ( is_array( $r ) ) {
			list( $command ) = $r;

			if ( $command->can_have_subcommands() ) {
				$command->show_usage();
				// phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- Top-level runner exit after showing composite command usage.
				exit;
			}
		}
	}

	private function run_command_and_exit( string $help_exit_warning = '' ): void {
		// The requested command may run while WordPress is still loading, for
		// example from the `wp_die()` handler used by `wp help`.
		$this->is_loading_wordpress = false;

		$this->show_synopsis_if_composite_command();
		$this->run_command( $this->arguments, $this->assoc_args );
		if ( $this->cmd_starts_with( [ 'help' ] ) ) {
			// Help couldn't find the command so exit with suggestion.
			$suggestion_or_disabled = $this->find_command_to_run( array_slice( $this->arguments, 1 ) );
			if ( is_string( $suggestion_or_disabled ) ) {
				if ( $help_exit_warning ) {
					WP_CLI::warning( $help_exit_warning );
				}
				WP_CLI::error( $suggestion_or_disabled );
			}
			// Should never get here.
		}
		// phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- Normal top-level runner exit after command completion.
		exit;
	}

	/**
	 * Perform a command against a remote server over SSH (or a container using
	 * scheme of "docker", "docker-compose", or "docker-compose-run").
	 *
	 * @param string $connection_string Passed connection string.
	 */
	private function run_ssh_command( string $connection_string ): void {

		/**
		 * Action triggered before executing a command through any supported
		 * remote execution mode, including SSH, Vagrant, Docker, and Docker Compose.
		 */
		WP_CLI::do_hook( 'before_ssh' );

		$bits = Utils\parse_ssh_url( $connection_string );

		$pre_cmd = Utils\get_env_or_config( 'WP_CLI_SSH_PRE_CMD' );
		if ( $pre_cmd ) {
			WP_CLI::warning( "WP_CLI_SSH_PRE_CMD found, executing the following command(s) on the remote machine:\n $pre_cmd" );

			$pre_cmd = rtrim( $pre_cmd, ';' ) . '; ';
		}

		$env_vars = '';
		if ( ! isset( $bits['scheme'] ) || 'docker-compose-run' !== $bits['scheme'] ) {
			if ( getenv( 'WP_CLI_STRICT_ARGS_MODE' ) ) {
				$env_vars .= 'WP_CLI_STRICT_ARGS_MODE=1 ';
			}
			$env_vars .= 'WP_CLI_SSH_RUN=1 ';
		}

		$wp_binary = $this->get_ssh_binary();
		/** @var array<int, string> $wp_args */
		$wp_args = array_slice( (array) $GLOBALS['argv'], 1 );

		// The alias can be selected by a leading @alias or by --alias in any position.
		// Drop a leading @alias just as init_config() does, including when --alias overrode it
		// or when it is not forwarded below (e.g. a trailing newline).
		$leading_alias = isset( $wp_args[0] ) && '@' . $this->alias === $wp_args[0];
		if ( isset( $wp_args[0] ) && preg_match( '#' . Configurator::ALIAS_REGEX . '#', $wp_args[0] ) ) {
			array_shift( $wp_args );
		}

		// Only forward names the remote alias parser accepts, as the name goes into the remote command unquoted.
		// The D modifier stops $ from matching before a trailing newline.
		$strict_mode = (bool) getenv( 'WP_CLI_STRICT_ARGS_MODE' );
		$valid_alias = null !== $this->alias && preg_match( '#' . Configurator::ALIAS_REGEX . '#D', '@' . $this->alias );
		if ( $valid_alias && ( $leading_alias || self::has_ssh_option_arg( $wp_args, "--alias={$this->alias}", $strict_mode ) ) ) {
			$runtime_alias = [];
			$alias_config  = $this->aliases[ $this->alias ];
			if ( is_array( $alias_config ) ) {
				foreach ( $alias_config as $key => $value ) {
					// Skip connection-specific keys as they are not relevant to the remote WP-CLI instance.
					if ( in_array( $key, [ 'ssh', 'http', 'proxyjump', 'key', 'ssh_config', 'ssh-binary' ], true ) ) {
						continue;
					}
					$runtime_alias[ $key ] = $value;
				}
			}
			if ( ! empty( $runtime_alias ) ) {
				$encoded_alias = json_encode(
					[
						'@' . $this->alias => $runtime_alias,
					]
				);
				if ( false !== $encoded_alias ) {
					$wp_binary = "env WP_CLI_RUNTIME_ALIAS='" . str_replace( "'", "'\\''", $encoded_alias ) . "' {$wp_binary} @{$this->alias}";
				}
			}
		}

		$wp_args = self::filter_ssh_args( $wp_args, $strict_mode );

		// Build command with minimal quoting to improve readability in debug output.
		// Arguments are only quoted if they contain characters outside the safe set.
		// This avoids double-escaping appearance while maintaining security:
		// 1. Here: Quote args with special chars for the remote shell
		// 2. generate_ssh_command(): Wrap entire command for local shell
		//
		// Safe characters: alphanumeric, hyphen, underscore, equals, dot, forward slash, colon
		// - Hyphens (including at start like --debug) are safe because they're part of the
		//   wp-cli command string that's passed to the remote shell, not SSH options
		// - Forward slash and colon are included because they're common in paths and URLs
		//   (e.g., --url=https://example.com/path) and are not shell metacharacters
		// - All other characters (spaces, quotes, $, &, |, etc.) trigger quoting via escapeshellarg()
		$escaped_args = [];
		/** @var string $arg */
		foreach ( $wp_args as $arg ) {
			// Quote empty strings and arguments with any characters outside the safe set.
			// The empty string check is explicit for clarity, though regex would also catch it.
			// Anchor with \A and \z rather than ^ and $: PCRE's $ also matches just before a
			// trailing newline, which would let a value ending in "\n" skip escaping and smuggle
			// a command separator into the remote shell command.
			if ( '' !== $arg && preg_match( '/\A[a-zA-Z0-9_=.\/:-]+\z/', $arg ) ) {
				$escaped_args[] = $arg;
			} else {
				$escaped_args[] = escapeshellarg( $arg );
			}
		}
		$wp_command = $pre_cmd . $env_vars . $wp_binary . ' ' . implode( ' ', $escaped_args );

		$escaped_command = $this->generate_ssh_command( $bits, $wp_command );

		passthru( $escaped_command, $exit_code );
		if ( 255 === $exit_code ) {
			WP_CLI::error( 'Cannot connect over SSH using provided configuration.', 255 );
		} else {
			// phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- Propagates remote SSH command exit code at top level.
			exit( $exit_code );
		}
	}

	/**
	 * Generate a shell command from the parsed connection string.
	 *
	 * @param array<string, mixed> $bits Parsed connection string.
	 * @param string $wp_command WP-CLI command to run.
	 * @return string
	 */
	private function generate_ssh_command( $bits, $wp_command ) {
		$escaped_command = '';

		// Get additional SSH arguments if provided.
		$ssh_args_config = WP_CLI::get_config( 'ssh-args' );
		$ssh_args        = is_array( $ssh_args_config ) && ! empty( $ssh_args_config )
			? implode( ' ', array_map( 'escapeshellarg', $ssh_args_config ) )
			: '';

		// Vagrant ssh-config.
		$is_vagrant_ssh = false;
		if ( isset( $bits['scheme'] ) && 'vagrant' === $bits['scheme'] ) {
			$cache     = WP_CLI::get_cache();
			$cache_key = 'vagrant:' . $this->project_config_path;
			if ( $cache->has( $cache_key ) ) {
				$cached = (string) $cache->read( $cache_key );
				$values = json_decode( $cached, true );
			} else {
				$ssh_config = (string) shell_exec( 'vagrant ssh-config 2>/dev/null' );
				if ( preg_match_all( '#\s*(?<NAME>[a-zA-Z]+)\s(?<VALUE>.+)\s*#', $ssh_config, $matches ) ) {
					$values = array_combine( $matches['NAME'], $matches['VALUE'] );
					$cache->write( $cache_key, (string) json_encode( $values ) );
				}
			}

			/**
			 * @var array{HostName?: string, Port?: int, User?: string, IdentityFile?: string} $values
			 */

			if ( empty( $bits['host'] ) || ( isset( $values['Host'] ) && $bits['host'] === $values['Host'] ) ) {
				$bits['scheme'] = 'ssh';
				$bits['host']   = isset( $values['HostName'] ) ? $values['HostName'] : '';
				$bits['port']   = isset( $values['Port'] ) ? $values['Port'] : '';
				$bits['user']   = isset( $values['User'] ) ? $values['User'] : '';
				$bits['key']    = isset( $values['IdentityFile'] ) ? $values['IdentityFile'] : '';
				$is_vagrant_ssh = true;
			}
		}

		// Set default values.
		$scheme = isset( $bits['scheme'] ) ? $bits['scheme'] : null;
		foreach ( [ 'scheme', 'user', 'host', 'port', 'path', 'key', 'proxyjump', 'ssh_config' ] as $bit ) {
			if ( empty( $bits[ $bit ] ) ) {
				// For 'path', only fall back to runner config for docker schemes which require --workdir.
				// SSH schemes pass alias path via WP_CLI_RUNTIME_ALIAS to the remote WP-CLI instance.
				$should_fallback = 'path' !== $bit || in_array( $scheme, [ 'docker', 'docker-compose', 'docker-compose-run' ], true );

				if ( $should_fallback ) {
					if ( ! empty( $this->config[ $bit ] ) && is_scalar( $this->config[ $bit ] ) ) {
						$bits[ $bit ] = (string) $this->config[ $bit ];
					} elseif ( ! empty( $this->extra_config[ $bit ] ) && is_scalar( $this->extra_config[ $bit ] ) ) {
						$bits[ $bit ] = (string) $this->extra_config[ $bit ];
					}
				}
			}

			if ( ! isset( $bits[ $bit ] ) ) {
				$bits[ $bit ] = null;
			}
		}

		if ( null !== $this->alias ) {
			$alias_config = isset( $this->aliases[ $this->alias ] ) ? $this->aliases[ $this->alias ] : false;

			if ( is_array( $alias_config ) ) {
				foreach ( [ 'proxyjump', 'key', 'ssh_config' ] as $bit ) {
					if ( isset( $alias_config[ $bit ] ) ) {
						$bits[ $bit ] = $alias_config[ $bit ];
					}
				}
			}
		}

		$bits = $this->validate_ssh_bits( $bits );

		foreach ( [ 'scheme', 'user', 'host', 'port', 'path', 'key', 'proxyjump', 'ssh_config' ] as $bit ) {
			WP_CLI::debug( 'SSH ' . $bit . ': ' . ( $bits[ $bit ] ?? '' ), 'bootstrap' );
		}

		/*
		 * posix_isatty(STDIN) is generally true unless something was passed on stdin
		 * If autodetection leads to false (fd on stdin), then `-i` is passed to `docker` cmd
		 * (unless WP_CLI_DOCKER_NO_INTERACTIVE is set)
		 */
		$is_stdout_tty = function_exists( 'posix_isatty' ) && posix_isatty( STDOUT );
		$is_stdin_tty  = function_exists( 'posix_isatty' ) ? posix_isatty( STDIN ) : true;

		$docker_compose_cmd = 'docker-compose';
		if ( in_array( $bits['scheme'], [ 'docker-compose', 'docker-compose-run' ], true ) ) {
			$docker_compose_v2_version_cmd = Utils\esc_cmd( Utils\force_env_on_nix_systems( 'docker' ) . ' compose %s', 'version' );
			$docker_compose_cmd            = ! empty( Process::create( $docker_compose_v2_version_cmd )->run()->stdout )
				? 'docker compose'
				: 'docker-compose';
		}

		if ( 'docker' === $bits['scheme'] ) {
			$command = 'docker exec %s%s%s%s%s%s sh -c %s';

			$escaped_command = sprintf(
				$command,
				$ssh_args ? $ssh_args . ' ' : '',
				$bits['user'] ? '--user ' . escapeshellarg( $bits['user'] ) . ' ' : '',
				$bits['path'] ? '--workdir ' . escapeshellarg( $bits['path'] ) . ' ' : '',
				$is_stdout_tty && ! Utils\get_env_or_config( 'WP_CLI_DOCKER_NO_TTY' ) ? '-t  ' : '',
				$is_stdin_tty || Utils\get_env_or_config( 'WP_CLI_DOCKER_NO_INTERACTIVE' ) ? '' : '-i ',
				escapeshellarg( $bits['host'] ),
				escapeshellarg( $wp_command )
			);
		}

		if ( 'docker-compose' === $bits['scheme'] ) {
			$command = '%s exec %s%s%s%s%s sh -c %s';

			$escaped_command = sprintf(
				$command,
				$docker_compose_cmd,
				$ssh_args ? $ssh_args . ' ' : '',
				$bits['user'] ? '--user ' . escapeshellarg( $bits['user'] ) . ' ' : '',
				$bits['path'] ? '--workdir ' . escapeshellarg( $bits['path'] ) . ' ' : '',
				$is_stdout_tty || Utils\get_env_or_config( 'WP_CLI_DOCKER_NO_TTY' ) ? '' : '-T ',
				escapeshellarg( $bits['host'] ),
				escapeshellarg( $wp_command )
			);
		}

		if ( 'docker-compose-run' === $bits['scheme'] ) {
			$command = '%s run %s%s%s%s%s%s%s %s';

			$env_flags = '-e WP_CLI_SSH_RUN=1 ';
			if ( getenv( 'WP_CLI_STRICT_ARGS_MODE' ) ) {
				$env_flags .= '-e WP_CLI_STRICT_ARGS_MODE=1 ';
			}

			$escaped_command = sprintf(
				$command,
				$docker_compose_cmd,
				$ssh_args ? $ssh_args . ' ' : '',
				$bits['user'] ? '--user ' . escapeshellarg( $bits['user'] ) . ' ' : '',
				$bits['path'] ? '--workdir ' . escapeshellarg( $bits['path'] ) . ' ' : '',
				$is_stdout_tty || Utils\get_env_or_config( 'WP_CLI_DOCKER_NO_TTY' ) ? '' : '-T ',
				$is_stdin_tty || Utils\get_env_or_config( 'WP_CLI_DOCKER_NO_INTERACTIVE' ) ? '' : '-i ',
				$env_flags,
				escapeshellarg( $bits['host'] ),
				$wp_command
			);
		}

		// For "vagrant" & "ssh" schemes which don't provide a working-directory option, use `cd`
		if ( $bits['path'] && in_array( $bits['scheme'], [ 'vagrant', 'ssh', null ], true ) ) {
			$wp_command = 'cd ' . Utils\escapeshellarg_preserve_tilde( $bits['path'] ) . '; ' . $wp_command;
		}

		// If we could not resolve the vagrant bits still, fallback to just `vagrant ssh`
		if ( 'vagrant' === $bits['scheme'] ) {
			$command = 'vagrant ssh' . ( $ssh_args ? ' ' . $ssh_args : '' ) . ' -c %s %s';

			$escaped_command = sprintf(
				$command,
				escapeshellarg( $wp_command ),
				escapeshellarg( $bits['host'] )
			);
		}

		// Default scheme is SSH.
		if ( 'ssh' === $bits['scheme'] || null === $bits['scheme'] ) {
			$command = 'ssh %s%s %s %s';

			if ( $bits['user'] ) {
				$bits['host'] = $bits['user'] . '@' . $bits['host'];
			}

			$command_args = [
				$bits['ssh_config'] ? sprintf( '-F %s', escapeshellarg( $bits['ssh_config'] ) ) : '',
				$bits['proxyjump'] ? sprintf( '-J %s', escapeshellarg( $bits['proxyjump'] ) ) : '',
				$bits['port'] ? sprintf( '-p %d', (int) $bits['port'] ) : '',
				$bits['key'] ? sprintf( '-i %s', escapeshellarg( $bits['key'] ) ) : '',
				$is_vagrant_ssh ? '-o StrictHostKeyChecking=no' : '',
				$is_vagrant_ssh ? '-o UserKnownHostsFile=/dev/null' : '',
				$is_vagrant_ssh ? '-o BatchMode=yes' : '',
				$is_stdout_tty ? '-t' : '-T',
				WP_CLI::get_config( 'debug' ) ? '-vvv' : '-q',
			];

			$escaped_command = sprintf(
				$command,
				$ssh_args ? $ssh_args . ' ' : '',
				implode( ' ', array_filter( $command_args ) ),
				escapeshellarg( $bits['host'] ),
				escapeshellarg( $wp_command )
			);
		}

		WP_CLI::debug( 'Running SSH command: ' . $escaped_command, 'bootstrap' );

		return $escaped_command;
	}

	/**
	 * Validate the values used to assemble an SSH command.
	 *
	 * Values that start with a hyphen would be picked up as options by the
	 * `ssh` binary instead of being treated as the value they are meant to be.
	 * Values that are not strings cannot be escaped and are rejected as well,
	 * as they can only stem from a malformed alias configuration.
	 *
	 * Missing values default to `null`, except for the host, which defaults to
	 * an empty string as it is always passed along to the command.
	 *
	 * @param array<string, mixed> $bits Parsed connection string.
	 * @return array{scheme: string|null, user: string|null, host: string, port: string|null, path: string|null, key: string|null, proxyjump: string|null, ssh_config: string|null} Validated connection string.
	 */
	private function validate_ssh_bits( $bits ) {
		$validated = [
			'scheme'     => null,
			'user'       => null,
			'host'       => '',
			'port'       => null,
			'path'       => null,
			'key'        => null,
			'proxyjump'  => null,
			'ssh_config' => null,
		];

		// These values are passed to the `ssh` binary as separate arguments.
		$argument_bits = [ 'user', 'host', 'key', 'proxyjump', 'ssh_config' ];

		foreach ( array_keys( $validated ) as $bit ) {
			$value = isset( $bits[ $bit ] ) ? $bits[ $bit ] : null;

			if ( null === $value || '' === $value ) {
				continue;
			}

			// The port is only ever used as a number, so allow integers as well.
			if ( 'port' === $bit && is_int( $value ) ) {
				$value = (string) $value;
			}

			if ( ! is_string( $value ) ) {
				WP_CLI::error( sprintf( 'Invalid SSH %s: value must be a string.', $bit ) );
			} elseif ( in_array( $bit, $argument_bits, true ) && 0 === strpos( $value, '-' ) ) {
				WP_CLI::error( sprintf( 'Invalid SSH %s: value cannot start with a hyphen.', $bit ) );
			} else {
				$validated[ $bit ] = $value;
			}
		}

		return $validated;
	}

	/**
	 * Get the binary command to execute remotely over SSH.
	 *
	 * Checks the runtime CLI config first, then the alias-level configuration,
	 * then global config (falling back to the file-configured value when a blank
	 * runtime or alias value replaced it), then WP_CLI_SSH_BINARY environment
	 * variable / config, falling back to 'wp'.
	 *
	 * @return string
	 */
	public function get_ssh_binary(): string {
		if ( isset( $this->runtime_config['ssh-binary'] ) && is_string( $this->runtime_config['ssh-binary'] ) && '' !== trim( $this->runtime_config['ssh-binary'] ) ) {
			return trim( $this->runtime_config['ssh-binary'] );
		}

		if ( null !== $this->alias && isset( $this->aliases[ $this->alias ] ) && is_array( $this->aliases[ $this->alias ] ) ) {
			$alias_config = $this->aliases[ $this->alias ];
			if ( isset( $alias_config['ssh-binary'] ) ) {
				if ( ! is_string( $alias_config['ssh-binary'] ) ) {
					WP_CLI::error( 'Invalid SSH ssh-binary: value must be a string.' );
				}
				if ( '' !== trim( $alias_config['ssh-binary'] ) ) {
					return trim( $alias_config['ssh-binary'] );
				}
			}
		}

		$config_binary = WP_CLI::get_config( 'ssh-binary' );
		if ( is_string( $config_binary ) && '' !== trim( $config_binary ) ) {
			return trim( $config_binary );
		}

		// A blank runtime or alias value may have replaced the global config value above.
		if ( is_string( $this->file_ssh_binary ) && '' !== trim( $this->file_ssh_binary ) ) {
			return trim( $this->file_ssh_binary );
		}

		$env_binary = Utils\get_env_or_config( 'WP_CLI_SSH_BINARY' );
		if ( is_string( $env_binary ) && '' !== trim( $env_binary ) ) {
			return trim( $env_binary );
		}

		return 'wp';
	}

	/**
	 * Check whether a given command is disabled by the config.
	 *
	 * @param Dispatcher\Subcommand|Dispatcher\CompositeCommand $command
	 * @return bool
	 */
	public function is_command_disabled( $command ) {
		return false !== $this->get_command_disabled_reason( $command );
	}

	/**
	 * Get the reason why a command is disabled, or false if it isn't.
	 *
	 * @param Dispatcher\Subcommand|Dispatcher\CompositeCommand $command
	 * @return string|false Reason string, or false if the command is not disabled.
	 */
	public function get_command_disabled_reason( $command ) {
		if ( $command instanceof Dispatcher\DisabledCommand ) {
			return $command->get_disabled_reason();
		}

		$path = implode( ' ', array_slice( Dispatcher\get_path( $command ), 1 ) );
		/**
		 * @var string[] $disabled_commands
		 */
		$disabled_commands = $this->config['disabled_commands'];
		if ( in_array( $path, $disabled_commands, true ) ) {
			return 'Disabled via configuration file';
		}
		return false;
	}

	/**
	 * Returns wp-config.php code, skipping the loading of wp-settings.php.
	 *
	 * @param string $wp_config_path Optional. Config file path. If left empty, it tries to
	 *                               locate the wp-config.php file automatically.
	 *
	 * @return string
	 */
	public function get_wp_config_code( $wp_config_path = '' ) {
		if ( empty( $wp_config_path ) ) {
			$wp_config_path = (string) Utils\locate_wp_config();
		}

		$wp_config_code = (string) file_get_contents( $wp_config_path );

		// Detect and strip byte-order marks (BOMs).
		// This code assumes they can only be found on the first line.
		foreach ( self::BYTE_ORDER_MARKS as $bom_name => $bom_sequence ) {
			WP_CLI::debug( "Looking for {$bom_name} BOM", 'bootstrap' );

			$length = strlen( $bom_sequence );

			while ( substr( $wp_config_code, 0, $length ) === $bom_sequence ) {
				WP_CLI::warning(
					"{$bom_name} byte-order mark (BOM) detected in wp-config.php file, stripping it for parsing."
				);

				$wp_config_code = substr( $wp_config_code, $length );
			}
		}

		$count = 0;

		$wp_config_code = (string) preg_replace( '/\s*require(?:_once)?\s*.*wp-settings\.php.*\s*;/', '', $wp_config_code, -1, $count );

		if ( 0 === $count ) {
			WP_CLI::error( 'Strange wp-config.php file: wp-settings.php is not loaded directly.' );
		}

		$source = Path::replace_path_consts( $wp_config_code, $wp_config_path );
		return (string) preg_replace( '|^\s*\<\?php\s*|', '', $source );
	}

	/**
	 * Transparently convert deprecated syntaxes
	 *
	 * @param array<int, string>   $args
	 * @param array<string, mixed> $assoc_args
	 * @return array{0: array<int, string>, 1: array<string, mixed>}
	 */
	private static function back_compat_conversions( $args, $assoc_args ) {
		// On Windows (PowerShell), command substitution like $(wp post list --format=ids)
		// returns space-separated values as a single string argument instead of separate arguments.
		// Split such arguments to maintain compatibility with Unix-like behavior.
		if ( Utils\is_windows() ) {
			$split_args = [];
			foreach ( $args as $arg ) {
				// Check if the argument contains space-separated numeric IDs
				// We only split if the entire argument matches the pattern of space-separated numbers
				if ( is_string( $arg ) && preg_match( '/^\d+(\s+\d+)+$/', $arg ) ) {
					// Split on whitespace and add each ID as a separate argument
					$ids = preg_split( '/\s+/', $arg, -1, PREG_SPLIT_NO_EMPTY );
					if ( false !== $ids ) {
						array_push( $split_args, ...$ids );
					}
				} else {
					$split_args[] = $arg;
				}
			}
			$args = $split_args;
		}

		$top_level_aliases = [
			'sql'  => 'db',
			'blog' => 'site',
		];
		if ( count( $args ) > 0 ) {
			foreach ( $top_level_aliases as $old => $new ) {
				if ( $old === $args[0] ) {
					self::deprecated_syntax( "wp {$old}", "wp {$new}" );
					$args[0] = $new;
					break;
				}
			}
		}

		// *-meta  ->  * meta
		if ( ! empty( $args ) && preg_match( '/(post|comment|user|network)-meta/', (string) $args[0], $matches ) ) {
			self::deprecated_syntax( "wp {$args[0]}", "wp {$matches[1]} meta" );
			array_shift( $args );
			array_unshift( $args, 'meta' );
			array_unshift( $args, $matches[1] );
		}

		// cli aliases  ->  cli alias list
		if ( [ 'cli', 'aliases' ] === array_slice( $args, 0, 2 ) ) {
			self::deprecated_syntax( 'wp cli aliases', 'wp cli alias list' );
			list( $args[0], $args[1], $args[2] ) = [ 'cli', 'alias', 'list' ];
		}

		// core (multsite-)install --admin_name=  ->  --admin_user=
		if ( count( $args ) > 0 && 'core' === $args[0] && isset( $assoc_args['admin_name'] ) ) {
			self::deprecated_syntax( '--admin_name', '--admin_user' );
			$assoc_args['admin_user'] = $assoc_args['admin_name'];
			unset( $assoc_args['admin_name'] );
		}

		// core config  ->  config create
		if ( [ 'core', 'config' ] === array_slice( $args, 0, 2 ) ) {
			self::deprecated_syntax( 'wp core config', 'wp config create' );
			list( $args[0], $args[1] ) = [ 'config', 'create' ];
		}
		// core language  ->  language core
		if ( [ 'core', 'language' ] === array_slice( $args, 0, 2 ) ) {
			self::deprecated_syntax( 'wp core language', 'wp language core' );
			list( $args[0], $args[1] ) = [ 'language', 'core' ];
		}

		// checksum core  ->  core verify-checksums
		if ( [ 'checksum', 'core' ] === array_slice( $args, 0, 2 ) ) {
			self::deprecated_syntax( 'wp checksum core', 'wp core verify-checksums' );
			list( $args[0], $args[1] ) = [ 'core', 'verify-checksums' ];
		}

		// checksum plugin  ->  plugin verify-checksums
		if ( [ 'checksum', 'plugin' ] === array_slice( $args, 0, 2 ) ) {
			self::deprecated_syntax( 'wp checksum plugin', 'wp plugin verify-checksums' );
			list( $args[0], $args[1] ) = [ 'plugin', 'verify-checksums' ];
		}

		// site create --site_id=  ->  site create --network_id=
		if ( count( $args ) >= 2 && 'site' === $args[0] && 'create' === $args[1] && isset( $assoc_args['site_id'] ) ) {
			self::deprecated_syntax( '--site_id', '--network_id' );
			$assoc_args['network_id'] = $assoc_args['site_id'];
			unset( $assoc_args['site_id'] );
		}

		// {plugin|theme} update-all  ->  {plugin|theme} update --all
		if ( count( $args ) > 1 && in_array( $args[0], [ 'plugin', 'theme' ], true )
			&& 'update-all' === $args[1]
		) {
			self::deprecated_syntax( "wp {$args[0]} update-all", "wp {$args[0]} update --all" );
			$args[1]           = 'update';
			$assoc_args['all'] = true;
		}

		// transient delete-expired  ->  transient delete --expired
		if ( count( $args ) > 1 && 'transient' === $args[0] && 'delete-expired' === $args[1] ) {
			self::deprecated_syntax( 'wp transient delete-expired', 'wp transient delete --expired' );
			$args[1]               = 'delete';
			$assoc_args['expired'] = true;
		}

		// transient delete-all  ->  transient delete --all
		if ( count( $args ) > 1 && 'transient' === $args[0] && 'delete-all' === $args[1] ) {
			self::deprecated_syntax( 'wp transient delete-all', 'wp transient delete --all' );
			$args[1]           = 'delete';
			$assoc_args['all'] = true;
		}

		// plugin scaffold  ->  scaffold plugin
		if ( [ 'plugin', 'scaffold' ] === array_slice( $args, 0, 2 ) ) {
			self::deprecated_syntax( 'wp plugin scaffold', 'wp scaffold plugin' );
			list( $args[0], $args[1] ) = [ $args[1], $args[0] ];
		}

		// foo --help  ->  help foo
		if ( isset( $assoc_args['help'] ) ) {
			array_unshift( $args, 'help' );
			unset( $assoc_args['help'] );
		}

		// {post|user} list --ids  ->  {post|user} list --format=ids
		if ( count( $args ) > 1 && in_array( $args[0], [ 'post', 'user' ], true )
			&& 'list' === $args[1]
			&& isset( $assoc_args['ids'] )
		) {
			self::deprecated_syntax( '--ids', '--format=ids' );
			$assoc_args['format'] = 'ids';
			unset( $assoc_args['ids'] );
		}

		// --json  ->  --format=json
		if ( isset( $assoc_args['json'] ) ) {
			$assoc_args['format'] = 'json';
			unset( $assoc_args['json'] );
		}

		// --{version|info}  ->  cli {version|info}
		if ( empty( $args ) ) {
			$special_flags = [ 'version', 'info' ];
			foreach ( $special_flags as $key ) {
				if ( isset( $assoc_args[ $key ] ) ) {
					$args = [ 'cli', $key ];
					unset( $assoc_args[ $key ] );
					break;
				}
			}
		}

		// (post|comment|site|term) url  --> (post|comment|site|term) list --*__in --field=url
		if ( count( $args ) >= 2 && in_array( $args[0], [ 'post', 'comment', 'site', 'term' ], true ) && 'url' === $args[1] ) {
			self::deprecated_syntax( "wp {$args[0]} url", "wp {$args[0]} list --field=url" );
			switch ( $args[0] ) {
				case 'post':
					$post_ids                = array_slice( $args, 2 );
					$args                    = [ 'post', 'list' ];
					$assoc_args['post__in']  = implode( ',', $post_ids );
					$assoc_args['post_type'] = 'any';
					$assoc_args['orderby']   = 'post__in';
					$assoc_args['field']     = 'url';
					break;
				case 'comment':
					$comment_ids               = array_slice( $args, 2 );
					$args                      = [ 'comment', 'list' ];
					$assoc_args['comment__in'] = implode( ',', $comment_ids );
					$assoc_args['orderby']     = 'comment__in';
					$assoc_args['field']       = 'url';
					break;
				case 'site':
					$site_ids               = array_slice( $args, 2 );
					$args                   = [ 'site', 'list' ];
					$assoc_args['site__in'] = implode( ',', $site_ids );
					$assoc_args['field']    = 'url';
					break;
				case 'term':
					$taxonomy = '';
					if ( isset( $args[2] ) ) {
						$taxonomy = $args[2];
					}
					$term_ids              = array_slice( $args, 3 );
					$args                  = [ 'term', 'list', $taxonomy ];
					$assoc_args['include'] = implode( ',', $term_ids );
					$assoc_args['orderby'] = 'include';
					$assoc_args['field']   = 'url';
					break;
			}
		}

		// config get --[global|constant]=<global|constant> --> config get <name> --type=constant|variable
		// config get --> config list
		if ( count( $args ) === 2
			&& 'config' === $args[0]
			&& 'get' === $args[1] ) {
			if ( isset( $assoc_args['global'] ) ) {
				$name = $assoc_args['global'];
				$type = 'variable';
				unset( $assoc_args['global'] );
			} elseif ( isset( $assoc_args['constant'] ) ) {
				$name = $assoc_args['constant'];
				$type = 'constant';
				unset( $assoc_args['constant'] );
			}
			if ( ! empty( $name ) && ! empty( $type ) ) {
				$args[]             = $name;
				$assoc_args['type'] = $type;
			} else {
				// We had a 'config get' without a '<name>', so assume 'list' was wanted.
				$args[1] = 'list';
			}
		}

		return [
			array_values(
				array_map(
					function ( $v ) {
						return is_scalar( $v ) ? (string) $v : '';
					},
					$args
				)
			),
			$assoc_args,
		];
	}

	/**
	 * Emits a deprecation warning for a legacy command or flag syntax that is
	 * still rewritten by back_compat_conversions().
	 *
	 * The rewrite keeps working throughout the 3.x cycle. These syntaxes were
	 * never warned about before, so 3.0 is the first release to signal that they
	 * are on their way out; they are scheduled for removal in WP-CLI 4.0. See
	 * https://github.com/wp-cli/wp-cli/issues/6353.
	 *
	 * The conversion runs during the `ConfigureRunner` bootstrap step, before the
	 * logger is initialized, so this writes to STDERR directly, matching the
	 * existing `--blog`-style deprecation notice in Configurator.
	 *
	 * @param string $old_syntax The deprecated syntax that was used.
	 * @param string $new_syntax The modern replacement to use instead.
	 * @return void
	 */
	private static function deprecated_syntax( $old_syntax, $new_syntax ) {
		fwrite(
			STDERR,
			sprintf(
				"WP-CLI: The '%s' syntax is deprecated and will be removed in WP-CLI 4.0. Use '%s' instead.\n",
				$old_syntax,
				$new_syntax
			)
		);
	}

	/**
	 * Whether or not the output should be rendered in color
	 *
	 * @return bool
	 */
	public function in_color() {
		return $this->colorize;
	}

	/**
	 * @return void
	 */
	public function init_colorization() {
		if ( 'auto' === $this->config['color'] ) {
			$this->colorize = ( ! Utils\isPiped() && ! Utils\is_windows() );
		} else {
			$this->colorize = (bool) $this->config['color'];
		}
	}

	/**
	 * @return void
	 */
	public function init_logger() {
		if ( $this->config['quiet'] ) {
			$logger = new Loggers\Quiet( $this->in_color() );
		} else {
			$logger = new Loggers\Regular( $this->in_color() );
		}

		WP_CLI::set_logger( $logger );
	}

	/**
	 * @return array<string, array<int, string>>
	 */
	public function get_required_files() {
		return $this->required_files;
	}

	/**
	 * @return array<string, array<int, string>>
	 */
	public function get_exec_commands() {
		return $this->exec_commands;
	}

	/**
	 * Get the `trust-project-config` values defined in the global and system
	 * configuration files, keyed by source and ordered by precedence.
	 *
	 * @return array{global: array<int, mixed>, system: array<int, mixed>}
	 */
	public function get_trust_config_sources() {
		return $this->trust_config_sources;
	}

	/**
	 * Whether `quiet` is enabled on the command line or in the global/system
	 * configuration, ignoring any `quiet` setting in the project configuration.
	 *
	 * @internal
	 *
	 * @return bool
	 */
	public function is_trusted_quiet() {
		if ( is_array( $this->runtime_config ) && array_key_exists( 'quiet', $this->runtime_config ) ) {
			return (bool) $this->runtime_config['quiet'];
		}

		return $this->trusted_quiet;
	}

	/**
	 * Get the files that make up the project configuration, in load order.
	 *
	 * @return array<int, string>
	 */
	public function get_project_config_files() {
		return $this->project_config_files;
	}

	/**
	 * Do WordPress core files exist?
	 */
	private function wp_exists(): bool {
		return file_exists( ABSPATH . 'wp-includes/version.php' );
	}

	/**
	 * Are WordPress core files readable?
	 */
	private function wp_is_readable(): bool {
		return is_readable( ABSPATH . 'wp-includes/version.php' );
	}

	private function check_wp_version(): void {
		$wp_exists      = $this->wp_exists();
		$wp_is_readable = $this->wp_is_readable();
		if ( ! $wp_exists || ! $wp_is_readable ) {
			$this->show_synopsis_if_composite_command();
			$is_help                = $this->cmd_starts_with( [ 'help' ] );
			$args                   = $is_help ? array_slice( $this->arguments, 1 ) : $this->arguments;
			$suggestion_or_disabled = $this->find_command_to_run( $args, $this->get_autocorrect_mode() );
			if ( is_string( $suggestion_or_disabled ) ) {
				if ( ! preg_match( '/disabled from the config file.$/', $suggestion_or_disabled ) ) {
					WP_CLI::warning( "No WordPress installation found. If the command '" . implode( ' ', $args ) . "' is in a plugin or theme, pass --path=`path/to/wordpress`." );
				}
				WP_CLI::error( $suggestion_or_disabled );
			}

			if ( $wp_exists && ! $wp_is_readable ) {
				WP_CLI::error(
					'It seems, the WordPress core files do not have the proper file permissions.'
				);
			}
			WP_CLI::error(
				"This does not seem to be a WordPress installation.\n" .
				'The used path is: ' . ABSPATH . "\n" .
				'Pass --path=`path/to/wordpress` or run `wp core download`.'
			);
		}

		global $wp_version;
		include ABSPATH . 'wp-includes/version.php';

		$minimum_version = '4.9';

		if ( version_compare( $wp_version, $minimum_version, '<' ) ) {
			WP_CLI::error(
				"WP-CLI needs WordPress $minimum_version or later to work properly. " .
				"The version currently installed is $wp_version.\n" .
				'Try running `wp core download --force`.'
			);
		}
	}

	/**
	 * @return void
	 */
	public function init_config() {
		$startup_dir  = getcwd();
		$configurator = WP_CLI::get_configurator();

		/**
		 * @var string[] $argv
		 */
		$argv = array_slice( (array) $GLOBALS['argv'], 1 );

		// Check if we use an alias with @foo syntax (must be done before parsing args)
		$this->alias = null;
		if ( ! empty( $argv[0] ) && preg_match( '#' . Configurator::ALIAS_REGEX . '#', $argv[0], $matches ) ) {
			$this->alias = substr( array_shift( $argv ), 1 ); // Remove the @ prefix and shift from argv
		}

		// Project configuration directives that need to be trusted before being acted upon,
		// along with the system/global configuration they are compared against.
		$gated_directives         = [];
		$gated_types              = [];
		$global_env               = [];
		$global_ssh_args          = [];
		$global_aliases           = [];
		$global_resolved_aliases  = [];
		$global_raw_requires      = [];
		$global_raw_root          = $configurator->get_raw_root_values();
		$global_root_user         = null;
		$global_root_path         = null;
		$global_connection        = [];
		$project_config           = $configurator->to_array();
		$project_aliases          = [];
		$project_resolved_aliases = [];
		$project_raw_req          = [];
		$project_raw_root         = $configurator->get_raw_root_values();
		$project_root_user        = null;
		$project_root_path        = null;
		$project_connection       = [];
		$project_config_hash      = '';

		// Root-level connection keys. Each of them decides where a command runs or
		// what the local `ssh` invocation looks like: `ssh_config` and `proxyjump`
		// reach the SSH command builder and can execute a local `ProxyCommand`,
		// `ssh-binary` chooses the command executed on the remote host (or passed
		// to `docker-compose run`), `key` picks the identity that is handed to a
		// remote host, and `ssh` / `http` redirect the whole command. `scheme`,
		// `host` and `port` fill in whatever `--ssh` leaves out: `scheme: vagrant`
		// or `docker-compose-run` turns `--ssh=<host>` into a local `vagrant` /
		// `docker compose` call that evaluates the project's Vagrantfile or
		// compose file. `ssh`, `ssh-binary` and `http` are declared in the config
		// spec, the others only exist as extra config.
		$root_connection_keys = [ 'ssh', 'ssh-binary', 'http', 'ssh_config', 'proxyjump', 'key', 'scheme', 'host', 'port' ];

		// File config
		{
			$this->system_config_path  = $this->get_system_config_path();
			$this->global_config_path  = $this->get_global_config_path();
			$this->project_config_path = $this->get_project_config_path();

			$configurator->merge_yml( (string) $this->system_config_path, $this->alias );
			$config                         = $configurator->to_array();
			$this->required_files['system'] = $config[0]['require'];
			$this->exec_commands['system']  = isset( $config[0]['exec'] ) ? (array) $config[0]['exec'] : [];
			$system_trust_values            = isset( $config[0]['trust-project-config'] ) ? (array) $config[0]['trust-project-config'] : [];
			$configurator->merge_yml( (string) $this->global_config_path, $this->alias );
			$config                         = $configurator->to_array();
			$this->required_files['global'] = isset( $config[0]['require'] ) ? (array) $config[0]['require'] : [];
			$this->exec_commands['global']  = isset( $config[0]['exec'] ) ? (array) $config[0]['exec'] : [];

			// CRITICAL / LOAD-BEARING ORDERING:
			// Snapshot the trust-project-config values from the system and global
			// configurations ONLY, BEFORE merging the project configuration. This
			// prevents a project configuration file from granting itself trust via
			// 'trust-project-config: true'.
			//
			// The setting is a `multiple` key, so the configurator appends the global
			// values to the system ones. Keep the two apart so that the global config
			// can override a system-wide value (e.g. system `true`, global `false`).
			$all_trust_values                     = isset( $config[0]['trust-project-config'] ) ? (array) $config[0]['trust-project-config'] : [];
			$this->trust_config_sources['global'] = array_values( array_slice( $all_trust_values, count( $system_trust_values ) ) );
			$this->trust_config_sources['system'] = array_values( $system_trust_values );
			$this->trusted_quiet                  = ! empty( $config[0]['quiet'] );

			$global_env              = isset( $config[1]['env'] ) && is_array( $config[1]['env'] ) ? $config[1]['env'] : [];
			$global_ssh_args         = isset( $config[0]['ssh-args'] ) ? (array) $config[0]['ssh-args'] : [];
			$global_aliases          = $configurator->get_raw_aliases( false );
			$global_resolved_aliases = $configurator->get_aliases( false );
			$global_raw_requires     = $configurator->get_raw_requires();
			$global_raw_root         = $configurator->get_raw_root_values();
			$global_root_user        = self::get_config_value( $config, 'user' );
			$global_root_path        = self::get_config_value( $config, 'path' );
			$global_connection       = self::get_connection_config( $config, $root_connection_keys, $global_raw_root['http'] );

			$project_config_snapshot         = [];
			$this->project_config_files      = $configurator->merge_yml( (string) $this->project_config_path, $this->alias, [], $project_config_snapshot, false );
			$project_config_hash             = Utils\hash_project_config_snapshot( $project_config_snapshot );
			$project_config                  = $configurator->to_array();
			$this->required_files['project'] = isset( $project_config[0]['require'] ) ? (array) $project_config[0]['require'] : [];
			$this->exec_commands['project']  = isset( $project_config[0]['exec'] ) ? (array) $project_config[0]['exec'] : [];
			$project_aliases                 = $configurator->get_raw_aliases( false );
			$project_resolved_aliases        = $configurator->get_aliases( false );
			$project_raw_req                 = $configurator->get_raw_requires();
			$project_raw_root                = $configurator->get_raw_root_values();
			$project_root_user               = self::get_config_value( $project_config, 'user' );
			$project_root_path               = self::get_config_value( $project_config, 'path' );
			$project_connection              = self::get_connection_config( $project_config, $root_connection_keys, $project_raw_root['http'] );
			$this->required_files['runtime'] = [];
			$this->exec_commands['runtime']  = [];
			// Keep the file-configured binary so a blank runtime or alias value cannot hide it.
			$this->file_ssh_binary = isset( $project_config[0]['ssh-binary'] ) ? $project_config[0]['ssh-binary'] : null;
		}

		// Runtime config and args
		{
			list( $args, $assoc_args, $this->runtime_config ) = $configurator->parse_args( $argv );

			list( $this->arguments, $this->assoc_args ) = self::back_compat_conversions(
				$args,
				$assoc_args
			);
		}

		if ( isset( $this->runtime_config['trust-project-config'] ) ) {
			$this->runtime_config['trust-project-config'] = Configurator::resolve_runtime_trust_config(
				$this->runtime_config['trust-project-config'],
				$startup_dir
			);
		}

		$configurator->merge_array( $this->runtime_config );

		// Check if --alias flag was used (takes precedence over @foo if both provided)
		// Compare explicitly so that an alias named `0` is not treated as empty.
		if ( isset( $this->runtime_config['alias'] ) && is_string( $this->runtime_config['alias'] ) && '' !== $this->runtime_config['alias'] ) {
			$this->alias = $this->runtime_config['alias'];
		}

		list( $this->config, $this->extra_config ) = $configurator->to_array();
		$this->aliases                             = $configurator->get_aliases();
		$this->raw_aliases                         = $configurator->get_raw_aliases();
		$this->add_at_all_alias( $this->aliases );
		$this->add_at_all_alias( $this->raw_aliases );
		/** @var array<int, string> $runtime_requires */
		$runtime_requires                = is_array( $this->config['require'] ) ? $this->config['require'] : ( is_scalar( $this->config['require'] ) ? [ (string) $this->config['require'] ] : [] );
		$this->required_files['runtime'] = $runtime_requires;
		/** @var array<int, string> $runtime_execs */
		$runtime_execs                  = is_array( $this->config['exec'] ) ? $this->config['exec'] : ( is_scalar( $this->config['exec'] ) ? [ (string) $this->config['exec'] ] : [] );
		$this->exec_commands['runtime'] = $runtime_execs;

		// Collect and verify the directives that originate from the project
		// configuration file before any of them is acted upon. This deliberately
		// runs after runtime argument parsing and `back_compat_conversions()` so
		// that `--trust-project-config` is honored and protected-command detection
		// uses the exact same converted arguments as DefineProtectedCommands
		// (e.g. `wp package --help` becomes `help package`, not protected).
		if ( $this->project_config_path ) {
			$exec_require_directives = [];
			$exec_require_types      = [];
			$other_directives        = [];
			$other_types             = [];

			// Include raw (pre-glob) `require` patterns alongside expanded paths so
			// a glob that currently matches nothing (e.g. when invoked from a
			// subdirectory) cannot be hidden during an "always" approval.
			$project_requires = [];
			foreach ( $project_raw_req as $req ) {
				if ( ! in_array( $req, $global_raw_requires, true )
					&& ! in_array( $req, $this->required_files['global'], true )
					&& ! in_array( $req, $project_requires, true )
				) {
					$project_requires[] = $req;
				}
			}
			foreach ( $this->required_files['project'] as $req ) {
				if ( ! in_array( $req, $this->required_files['global'], true )
					&& ! in_array( $req, $project_requires, true )
				) {
					$project_requires[] = $req;
				}
			}
			foreach ( $project_requires as $req ) {
				$exec_require_directives[] = 'require: ' . self::format_directive_value( $req );
				$exec_require_types[]      = 'require';
			}

			foreach ( $this->exec_commands['project'] as $ex ) {
				if ( ! in_array( $ex, $this->exec_commands['global'], true ) ) {
					$exec_require_directives[] = 'exec: ' . self::format_directive_value( $ex );
					$exec_require_types[]      = 'exec';
				}
			}

			// Gate non-safe env keys that are new, changed, or dropped relative to
			// the trusted system/global configuration. Without `_: { merge: true }`,
			// a project `env` block replaces the global one wholesale, so both
			// overrides and removals affect `Utils\get_env_or_config()`. Report only
			// the key and kind of change so literal credentials are never written
			// to STDERR in prompts or non-interactive warnings.
			$safe_env_keys   = [ 'WP_ENV', 'WP_DEBUG', 'WP_DEBUG_LOG', 'WP_DEBUG_DISPLAY' ];
			$project_env_all = isset( $project_config[1]['env'] ) && is_array( $project_config[1]['env'] ) ? $project_config[1]['env'] : [];
			foreach ( $project_env_all as $env_key => $env_value ) {
				if ( in_array( strtoupper( (string) $env_key ), $safe_env_keys, true ) ) {
					continue;
				}
				if ( ! array_key_exists( $env_key, $global_env ) ) {
					$other_directives[] = 'env: ' . $env_key . ' (added)';
					$other_types[]      = 'env';
				} elseif ( $env_value !== $global_env[ $env_key ] ) {
					$other_directives[] = 'env: ' . $env_key . ' (changed)';
					$other_types[]      = 'env';
				}
			}
			foreach ( array_keys( $global_env ) as $env_key ) {
				if ( in_array( strtoupper( (string) $env_key ), $safe_env_keys, true ) ) {
					continue;
				}
				if ( ! array_key_exists( $env_key, $project_env_all ) ) {
					$other_directives[] = 'env: ' . $env_key . ' (removed)';
					$other_types[]      = 'env';
				}
			}

			$project_ssh_args = isset( $project_config[0]['ssh-args'] ) ? (array) $project_config[0]['ssh-args'] : [];
			$global_ssh_count = count( $global_ssh_args );
			$new_ssh_args     = [];
			if ( array_slice( $project_ssh_args, 0, $global_ssh_count, true ) !== $global_ssh_args ) {
				$new_ssh_args = array_values( $project_ssh_args );
			} else {
				$added_ssh_args = array_values( array_slice( $project_ssh_args, $global_ssh_count ) );
				if ( [] !== $added_ssh_args && array_values( $global_ssh_args ) !== $added_ssh_args ) {
					$new_ssh_args = $added_ssh_args;
				}
			}
			foreach ( $new_ssh_args as $ssh_arg ) {
				$other_directives[] = 'ssh-args: ' . self::format_directive_value( $ssh_arg );
				$other_types[]      = 'ssh-args';
			}

			// Gate root-level connection keys that the project config introduces,
			// changes, or clears relative to the system/global config.
			foreach ( $project_connection as $connection_key => $project_value ) {
				$global_value  = $global_connection[ $connection_key ] ?? null;
				$project_empty = self::is_empty_connection_value( $project_value );
				$global_empty  = self::is_empty_connection_value( $global_value );
				if ( ( $project_empty && $global_empty ) || $global_value === $project_value ) {
					continue;
				}
				$other_directives[] = $project_empty
					? $connection_key . ': (removed)'
					: $connection_key . ': ' . self::format_directive_value( $project_value );
				$other_types[]      = $connection_key;
			}

			// Root `user` and `path` are benign for local runs, but `generate_ssh_command()`
			// falls back to root `user` whenever an SSH/container target omits `user@`, and
			// to root `path` (`--workdir`) for Docker schemes that omit a path. Only trigger
			// the gate when the active invocation can actually use the fallback (honoring
			// `--no-ssh`, `--user`, `--path`, `WP_CLI_SSH_RUN`, and active alias overrides),
			// while keeping fallbacks for the effective, root, and alias-defined `ssh`
			// targets to disclose if another directive triggers the gate so approving the
			// file cannot silently authorize them.
			$docker_schemes                  = [ 'docker', 'docker-compose', 'docker-compose-run' ];
			$in_ssh_run                      = (bool) getenv( 'WP_CLI_SSH_RUN' );
			$active_fallback_comparisons     = [];
			$disclosure_fallback_comparisons = [];
			$inactive_fallback_directives    = [];
			$inactive_fallback_types         = [];

			$active_alias_def = [];
			if ( null !== $this->alias && isset( $this->aliases[ $this->alias ] ) && is_array( $this->aliases[ $this->alias ] ) && ! isset( $this->aliases[ $this->alias ][0] ) ) {
				$active_alias_def = $this->aliases[ $this->alias ];
			}
			$ssh_from_cli  = isset( $this->runtime_config['ssh'] ) && '' !== $this->runtime_config['ssh'];
			$effective_ssh = $this->config['ssh'];
			if ( array_key_exists( 'ssh', $active_alias_def ) && ! array_key_exists( 'ssh', $this->runtime_config ) ) {
				$effective_ssh = $active_alias_def['ssh'];
			}
			if ( $in_ssh_run && ! $ssh_from_cli ) {
				$effective_ssh = false;
			}
			if ( is_string( $effective_ssh ) && '' !== $effective_ssh ) {
				$effective_ssh_bits = Utils\parse_ssh_url( $effective_ssh );
				if ( empty( $effective_ssh_bits['user'] )
					&& ! isset( $this->runtime_config['user'] )
					&& ! array_key_exists( 'user', $active_alias_def )
				) {
					$active_fallback_comparisons['user'] = [ $global_root_user, $project_root_user ];
				}
				if ( empty( $effective_ssh_bits['path'] )
					&& ! isset( $this->runtime_config['path'] )
					&& ! array_key_exists( 'path', $active_alias_def )
					&& isset( $effective_ssh_bits['scheme'] )
					&& in_array( $effective_ssh_bits['scheme'], $docker_schemes, true )
				) {
					$active_fallback_comparisons['path'] = [ $global_root_path, $project_root_path ];
				}
			}

			$disclosure_ssh_targets = [];
			if ( is_string( $effective_ssh ) && '' !== $effective_ssh ) {
				// If `--ssh` came from the CLI, a later run without the active alias would
				// also fall back to root `user`/`path`, so ignore active alias overrides.
				$disclosure_ssh_targets[] = [ $effective_ssh, $ssh_from_cli ? [] : $active_alias_def ];
			}
			$file_ssh = $project_connection['ssh'] ?? null;
			if ( is_string( $file_ssh ) && '' !== $file_ssh ) {
				$disclosure_ssh_targets[] = [ $file_ssh, [] ];
			}
			// Inspect both raw and resolved aliases (which include inherited system and
			// global aliases) so `${env.*}`-interpolated Docker targets are classified
			// accurately without printing resolved values, while raw entries still cover
			// targets whose environment variable is currently unset.
			foreach ( [ $project_aliases, $project_resolved_aliases ] as $alias_set ) {
				foreach ( $alias_set as $candidate_alias ) {
					if ( is_array( $candidate_alias )
						&& ! isset( $candidate_alias[0] )
						&& isset( $candidate_alias['ssh'] )
						&& is_string( $candidate_alias['ssh'] )
						&& '' !== $candidate_alias['ssh']
					) {
						$disclosure_ssh_targets[] = [ $candidate_alias['ssh'], $candidate_alias ];
					}
				}
			}
			foreach ( $disclosure_ssh_targets as $target ) {
				list( $target_ssh, $target_alias_def ) = $target;
				$target_bits                           = Utils\parse_ssh_url( $target_ssh );
				if ( ! isset( $disclosure_fallback_comparisons['user'] )
					&& empty( $target_bits['user'] )
					&& ! array_key_exists( 'user', $target_alias_def )
				) {
					$disclosure_fallback_comparisons['user'] = [ $global_raw_root['user'], $project_raw_root['user'] ];
				}
				if ( ! isset( $disclosure_fallback_comparisons['path'] )
					&& empty( $target_bits['path'] )
					&& ! array_key_exists( 'path', $target_alias_def )
					&& isset( $target_bits['scheme'] )
					&& in_array( $target_bits['scheme'], $docker_schemes, true )
				) {
					$disclosure_fallback_comparisons['path'] = [ $global_raw_root['path'], $project_raw_root['path'] ];
				}
			}

			foreach ( [ 'user', 'path' ] as $fallback_key ) {
				$candidates = [];
				if ( isset( $active_fallback_comparisons[ $fallback_key ] ) ) {
					$candidates[] = [ true, $active_fallback_comparisons[ $fallback_key ] ];
				}
				if ( isset( $disclosure_fallback_comparisons[ $fallback_key ] ) ) {
					$candidates[] = [ false, $disclosure_fallback_comparisons[ $fallback_key ] ];
				}
				foreach ( $candidates as $candidate ) {
					list( $is_active, $pair )             = $candidate;
					list( $global_value, $project_value ) = $pair;
					$project_empty                        = self::is_empty_connection_value( $project_value );
					$global_empty                         = self::is_empty_connection_value( $global_value );
					if ( ( $project_empty && $global_empty ) || $global_value === $project_value ) {
						continue;
					}
					$directive = $project_empty
						? $fallback_key . ': (removed)'
						: $fallback_key . ': ' . self::format_directive_value( $project_value );
					if ( $is_active ) {
						$other_directives[] = $directive;
						$other_types[]      = $fallback_key;
					} else {
						$inactive_fallback_directives[] = $directive;
						$inactive_fallback_types[]      = $fallback_key;
					}
					break;
				}
			}

			// Connection-related alias fields, each of which can redirect where a
			// command runs or inject options into the local `ssh` invocation.
			// `ssh_config` is as powerful as `ssh-args`, as an attacker-supplied SSH
			// configuration file can carry a `ProxyCommand` that `ssh` executes
			// locally. `path`, `url` and `user` are deliberately not gated for local
			// aliases, as pointing a project at a given install is the documented
			// purpose of a project configuration file.
			//
			// Raw, file-defined aliases are inspected (without `${env.*}` expansion
			// and without `WP_CLI_RUNTIME_ALIAS` shadowing) so secret environment
			// variables are never leaked into error/prompt output and aliases cannot
			// hide behind empty variables or a runtime alias during approval.
			$gated_alias_fields    = [ 'ssh', 'ssh-args', 'ssh-binary', 'ssh_config', 'proxyjump', 'key', 'http' ];
			$local_alias_fields    = [ 'user', 'url', 'path' ];
			$global_root_ssh       = ! self::is_empty_connection_value( $global_connection['ssh'] ?? null );
			$global_root_http      = ! self::is_empty_connection_value( $global_connection['http'] ?? null );
			$project_root_ssh      = ! self::is_empty_connection_value( $project_connection['ssh'] ?? null );
			$project_root_http     = ! self::is_empty_connection_value( $project_connection['http'] ?? null );
			$alias_group_cache     = [];
			$runtime_has_ssh       = isset( $this->runtime_config['ssh'] ) && is_string( $this->runtime_config['ssh'] ) && '' !== $this->runtime_config['ssh'];
			$runtime_has_http      = isset( $this->runtime_config['http'] ) && ! self::is_empty_connection_value( $this->runtime_config['http'] );
			$active_remote_aliases = [];

			// Explicit `--ssh` / `--http` overrides even a local alias (or an `ssh: false`
			// opt-out) in `set_alias()`, so the active alias (and any members of an active
			// alias group, including `@all`) can feed `generate_ssh_command()` and
			// `WP_CLI_RUNTIME_ALIAS` on this invocation.
			if ( ( $runtime_has_ssh || $runtime_has_http ) && null !== $this->alias ) {
				$alias_stack = [ $this->alias ];
				while ( ! empty( $alias_stack ) ) {
					$current_name = (string) array_pop( $alias_stack );
					if ( isset( $active_remote_aliases[ $current_name ] ) ) {
						continue;
					}
					$active_remote_aliases[ $current_name ] = true;
					if ( 'all' === $current_name && ! isset( $project_aliases['all'] ) ) {
						foreach ( array_keys( $project_aliases ) as $all_member ) {
							$alias_stack[] = (string) $all_member;
						}
					} elseif ( isset( $project_aliases[ $current_name ] ) && is_array( $project_aliases[ $current_name ] ) && isset( $project_aliases[ $current_name ][0] ) ) {
						foreach ( $project_aliases[ $current_name ] as $group_member ) {
							if ( is_scalar( $group_member ) ) {
								$alias_stack[] = (string) $group_member;
							}
						}
					}
				}
			}

			foreach ( $project_aliases as $alias_name => $alias_def ) {
				if ( ! is_array( $alias_def ) ) {
					continue;
				}

				$global_alias_exists = isset( $global_aliases[ $alias_name ] ) && is_array( $global_aliases[ $alias_name ] );
				$global_alias_def    = $global_alias_exists ? $global_aliases[ $alias_name ] : [];

				$project_is_group = isset( $alias_def[0] );
				$global_is_group  = isset( $global_alias_def[0] );

				if ( $global_is_group ) {
					if ( $alias_def !== $global_alias_def ) {
						$other_directives[] = 'alias @' . $alias_name . ': ' . self::format_directive_value( $alias_def );
						$other_types[]      = 'alias';
					}
					continue;
				}

				$global_is_remote = $global_alias_exists && self::alias_is_effectively_remote( $global_alias_def, $gated_alias_fields, $global_root_ssh, $global_root_http );
				$active_is_remote = isset( $active_remote_aliases[ (string) $alias_name ] );

				if ( $project_is_group ) {
					if ( $global_is_remote || $active_is_remote || self::alias_group_has_connection( (string) $alias_name, $alias_def, $project_aliases, $gated_alias_fields, $project_root_ssh, $project_root_http, $alias_group_cache ) ) {
						$other_directives[] = 'alias @' . $alias_name . ': ' . self::format_directive_value( $alias_def );
						$other_types[]      = 'alias';
					}
					continue;
				}

				$project_is_remote = self::alias_is_effectively_remote( $alias_def, $gated_alias_fields, $project_root_ssh, $project_root_http );
				$fields_to_check   = ( $global_is_remote || $project_is_remote || $active_is_remote )
					? array_merge( $gated_alias_fields, $local_alias_fields )
					: $gated_alias_fields;

				foreach ( $fields_to_check as $alias_field ) {
					$project_field_value = $alias_def[ $alias_field ] ?? null;
					$global_field_value  = $global_alias_def[ $alias_field ] ?? null;
					$project_empty       = self::is_empty_connection_value( $project_field_value );
					$global_empty        = self::is_empty_connection_value( $global_field_value );

					if ( $project_empty && $global_empty ) {
						// With a global root `ssh` or `http`, an explicit empty/false field
						// opts out of inheriting it while omitting the field inherits it.
						$has_global_root = ( 'ssh' === $alias_field && $global_root_ssh )
							|| ( 'http' === $alias_field && $global_root_http );
						if ( $global_alias_exists && $has_global_root ) {
							$project_opts_out = array_key_exists( $alias_field, $alias_def );
							$global_opts_out  = array_key_exists( $alias_field, $global_alias_def );
							if ( $project_opts_out !== $global_opts_out ) {
								$other_directives[] = 'alias @' . $alias_name . ': ' . $alias_field . ( $project_opts_out ? ' (removed)' : ' (inherited)' );
								$other_types[]      = 'alias';
							}
						}
						continue;
					}

					if ( $project_field_value === $global_field_value ) {
						// Local alias `path` is absolutized against the declaring config
						// file's directory in `Configurator::add_alias()`, so identical raw
						// relative paths (e.g. `./wp`) can resolve to different directories.
						// Compare resolved values while keeping the raw value for output so
						// `${env.*}` values are never leaked.
						if ( 'path' !== $alias_field ) {
							continue;
						}
						$global_resolved_path  = isset( $global_resolved_aliases[ $alias_name ] ) && is_array( $global_resolved_aliases[ $alias_name ] )
							? ( $global_resolved_aliases[ $alias_name ]['path'] ?? null )
							: null;
						$project_resolved_path = isset( $project_resolved_aliases[ $alias_name ] ) && is_array( $project_resolved_aliases[ $alias_name ] )
							? ( $project_resolved_aliases[ $alias_name ]['path'] ?? null )
							: null;
						if ( $project_resolved_path === $global_resolved_path ) {
							continue;
						}
					}

					$other_directives[] = $project_empty
						? 'alias @' . $alias_name . ': ' . $alias_field . ' (removed)'
						: 'alias @' . $alias_name . ': ' . $alias_field . '=' . self::format_directive_value( $project_field_value );
					$other_types[]      = 'alias';
				}
			}

			// Protected commands (`cli info`, `package`) never load `require` or `exec`
			// directives, see LoadRequiredCommand and LoadExecCommand, so skip gating
			// when those are the only gated directives. If another directive already
			// triggers the gate, include `require` and `exec` (as well as any inactive
			// root `user`/`path` SSH fallbacks) because approving the file (with "a"
			// or "y" propagated to child commands) covers the entire configuration,
			// not just the triggering directive.
			$is_protected_command = Bootstrap\DefineProtectedCommands::is_protected_command( $this->arguments );
			if ( ! $is_protected_command || ! empty( $other_directives ) ) {
				$gated_directives = array_merge( $exec_require_directives, $other_directives );
				$gated_types      = array_merge( $exec_require_types, $other_types );
			}
			if ( ! empty( $gated_directives ) && ! empty( $inactive_fallback_directives ) ) {
				$gated_directives = array_merge( $gated_directives, $inactive_fallback_directives );
				$gated_types      = array_merge( $gated_types, $inactive_fallback_types );
			}
		}

		if ( ! empty( $gated_directives ) ) {
			Utils\check_project_config_trust(
				(string) $this->project_config_path,
				$gated_directives,
				self::get_gated_directive_label( $gated_types ),
				$this->project_config_files,
				$project_config_hash
			);
		}
	}

	/**
	 * Read a configuration key from the declared or the extra configuration.
	 *
	 * @param array{0: array<string, mixed>, 1: array<string, mixed>} $config Configurator output.
	 * @param string                                                  $key    Configuration key.
	 * @return mixed|null Value, or null when the key is not set.
	 */
	private static function get_config_value( array $config, $key ) {
		if ( array_key_exists( $key, $config[0] ) && null !== $config[0][ $key ] ) {
			return $config[0][ $key ];
		}
		if ( array_key_exists( $key, $config[1] ) ) {
			return $config[1][ $key ];
		}
		return null;
	}

	/**
	 * Read the root-level connection settings from the configurator output.
	 *
	 * @param array{0: array<string, mixed>, 1: array<string, mixed>} $config   Configurator output.
	 * @param array<int, string>                                      $keys     Connection keys to read.
	 * @param mixed                                                   $raw_http Raw root-level `http` value from YAML files,
	 *                                                                          including when skipped for an active alias.
	 * @return array<string, mixed> Values keyed by connection key, null for keys that are not set.
	 */
	private static function get_connection_config( array $config, array $keys, $raw_http = null ) {
		$values = [];
		foreach ( $keys as $key ) {
			$values[ $key ] = 'http' === $key ? $raw_http : self::get_config_value( $config, $key );
		}

		return $values;
	}

	/**
	 * Whether a connection or alias field value counts as unset/empty.
	 *
	 * @param mixed $value Field value.
	 * @return bool
	 */
	private static function is_empty_connection_value( $value ) {
		return null === $value || '' === $value || false === $value || [] === $value;
	}

	/**
	 * Whether an alias definition carries any non-empty connection field.
	 *
	 * @param array<int|string, mixed> $alias_def         Alias definition.
	 * @param array<int, string>       $connection_fields Connection field names.
	 * @return bool
	 */
	private static function alias_has_connection_field( array $alias_def, array $connection_fields ) {
		foreach ( $connection_fields as $field ) {
			if ( isset( $alias_def[ $field ] ) && ! self::is_empty_connection_value( $alias_def[ $field ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a single (non-group) alias definition is effectively remote,
	 * accounting for inherited root-level `ssh` and `http` defaults unless the
	 * alias explicitly opts out with an empty/false value.
	 *
	 * @param array<int|string, mixed> $alias_def         Alias definition.
	 * @param array<int, string>       $connection_fields Connection field names.
	 * @param bool                     $root_has_ssh      Whether root config sets a non-empty `ssh`.
	 * @param bool                     $root_has_http     Whether root config sets a non-empty `http`.
	 * @return bool
	 */
	private static function alias_is_effectively_remote( array $alias_def, array $connection_fields, bool $root_has_ssh, bool $root_has_http ): bool {
		if ( self::alias_has_connection_field( $alias_def, $connection_fields ) ) {
			return true;
		}

		if ( $root_has_ssh && ! array_key_exists( 'ssh', $alias_def ) ) {
			return true;
		}

		// Root `http` is skipped under `@alias` syntax, but stays active under `--alias=<name>`.
		if ( $root_has_http && ! array_key_exists( 'http', $alias_def ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether an alias group references any effectively remote alias, directly
	 * or transitively (including the implicit `@all` group).
	 *
	 * Uses an iterative search with shared visitation and memoization so diamond
	 * DAGs of alias groups are traversed in linear time without risking stack
	 * exhaustion or poisoning the cache on cycles.
	 *
	 * @param string                   $root_name         Name of the group being checked.
	 * @param array<int|string, mixed> $group             Alias group members.
	 * @param array<string, mixed>     $all_aliases       All file-defined aliases.
	 * @param array<int, string>       $connection_fields Connection field names.
	 * @param bool                     $root_has_ssh      Whether root config sets a non-empty `ssh`.
	 * @param bool                     $root_has_http     Whether root config sets a non-empty `http`.
	 * @param array<string, bool>      $cache             Memoized reachability results across calls.
	 * @return bool
	 */
	private static function alias_group_has_connection( string $root_name, array $group, array $all_aliases, array $connection_fields, bool $root_has_ssh, bool $root_has_http, array &$cache ): bool {
		if ( isset( $cache[ $root_name ] ) ) {
			return $cache[ $root_name ];
		}

		$visited = [ $root_name => true ];
		$stack   = array_values( $group );

		while ( ! empty( $stack ) ) {
			$member = array_pop( $stack );
			if ( ! is_scalar( $member ) ) {
				continue;
			}
			$member_name = (string) $member;
			if ( isset( $visited[ $member_name ] ) ) {
				continue;
			}
			if ( isset( $cache[ $member_name ] ) ) {
				if ( $cache[ $member_name ] ) {
					$cache[ $root_name ] = true;
					return true;
				}
				continue;
			}
			$visited[ $member_name ] = true;

			if ( 'all' === $member_name && ! isset( $all_aliases['all'] ) ) {
				$all_remote = false;
				foreach ( $all_aliases as $candidate ) {
					if ( is_array( $candidate ) && ! isset( $candidate[0] ) && self::alias_is_effectively_remote( $candidate, $connection_fields, $root_has_ssh, $root_has_http ) ) {
						$all_remote = true;
						break;
					}
				}
				$cache['all'] = $all_remote;
				if ( $all_remote ) {
					$cache[ $root_name ] = true;
					return true;
				}
				continue;
			}

			if ( ! isset( $all_aliases[ $member_name ] ) || ! is_array( $all_aliases[ $member_name ] ) ) {
				$cache[ $member_name ] = false;
				continue;
			}

			$target = $all_aliases[ $member_name ];
			if ( isset( $target[0] ) ) {
				foreach ( $target as $nested_member ) {
					$stack[] = $nested_member;
				}
			} elseif ( self::alias_is_effectively_remote( $target, $connection_fields, $root_has_ssh, $root_has_http ) ) {
				$cache[ $member_name ] = true;
				$cache[ $root_name ]   = true;
				return true;
			} else {
				$cache[ $member_name ] = false;
			}
		}

		// Every reachable alias was exhausted without finding a remote target,
		// so none of the visited aliases can reach one (even through cycles).
		foreach ( array_keys( $visited ) as $visited_name ) {
			$cache[ (string) $visited_name ] = false;
		}

		return false;
	}

	/**
	 * Format a directive value safely as a string for trust prompts and errors.
	 *
	 * @param mixed $value Directive value from parsed YAML.
	 * @return string
	 */
	private static function format_directive_value( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		$encoded = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		return false !== $encoded ? $encoded : '<unencodable>';
	}

	/**
	 * Derive a human-readable label for a set of gated project configuration directives.
	 *
	 * Directives of a single type are reported as such, a mix of types is reported
	 * using the generic "project configuration" label.
	 *
	 * @param array<int, string> $types Types of the gated directives.
	 * @return string
	 */
	private static function get_gated_directive_label( array $types ) {
		$unique = array_values( array_unique( $types ) );

		if ( 1 === count( $unique ) && in_array( $unique[0], [ 'exec', 'require' ], true ) ) {
			return $unique[0];
		}

		return 'project configuration';
	}

	/**
	 * Add the @all alias to an aliases array if it doesn't already exist.
	 *
	 * @param array<string, mixed> $aliases Aliases array passed by reference.
	 * @return void
	 */
	private function add_at_all_alias( &$aliases ) {
		if ( count( $aliases ) && ! isset( $aliases['all'] ) ) {
			$aliases = [ 'all' => 'Run command against every registered alias.' ] + $aliases;
		}
	}

	/**
	 * Filter raw CLI arguments (excluding script name) for forwarding to
	 * child processes in an alias group.
	 *
	 * Preserves original argument order (including distinct global vs. local
	 * flags such as `--context` and `--` delimiters) while removing the
	 * group-selecting alias and global `--quiet` flag.
	 *
	 * @param array<int, string> $wp_args     Raw CLI arguments excluding script name.
	 * @param bool               $strict_mode Whether WP_CLI_STRICT_ARGS_MODE is active.
	 * @return array<int, string> Filtered arguments to forward to each alias subprocess.
	 */
	private static function filter_alias_group_args( array $wp_args, bool $strict_mode ): array {
		// Drop a leading @alias just as init_config() does.
		if ( isset( $wp_args[0] ) && preg_match( '#' . Configurator::ALIAS_REGEX . '#', $wp_args[0] ) ) {
			array_shift( $wp_args );
		}

		$forwarded       = [];
		$end_of_options  = false;
		$seen_positional = false;

		foreach ( $wp_args as $arg ) {
			if ( $end_of_options ) {
				$forwarded[] = $arg;
				continue;
			}

			if ( '--' === $arg ) {
				$end_of_options = true;
				$forwarded[]    = $arg;
				continue;
			}

			$is_negated = false;

			if ( preg_match( '|^--no-([^=]+)$|', $arg, $matches ) ) {
				$key        = $matches[1];
				$is_negated = true;
			} elseif ( preg_match( '|^--([^=]+)$|', $arg, $matches ) ) {
				$key = $matches[1];
			} elseif ( preg_match( '|^--([^=]+)=(.*)|s', $arg, $matches ) ) {
				$key = $matches[1];
			} elseif ( preg_match( '|^-([a-zA-Z])$|', $arg, $matches ) ) {
				$key = $matches[1];
			} elseif ( preg_match( '|^-([a-zA-Z])=(.*)|s', $arg, $matches ) ) {
				$key = $matches[1];
			} else {
				$seen_positional = true;
				$forwarded[]     = $arg;
				continue;
			}

			$is_runtime_flag = ! $strict_mode || ! $seen_positional;

			// Strip runtime --alias / --no-alias so each subprocess uses its own --alias=<member>,
			// and strip runtime --quiet so subprocesses still emit command output.
			if ( $is_runtime_flag && ( 'alias' === $key || ( 'quiet' === $key && ! $is_negated ) ) ) {
				continue;
			}

			$forwarded[] = $arg;
		}

		return $forwarded;
	}

	/**
	 * Determine whether a raw CLI token matches WP-CLI's option syntax.
	 *
	 * @param string $arg Raw CLI argument token.
	 * @return bool
	 */
	private static function is_option_arg( string $arg ): bool {
		return (bool) preg_match( '/^(?:--(?:no-)?[^=]+(?:=.*)?|-[a-zA-Z](?:=.*)?)$/s', $arg );
	}

	/**
	 * Check whether an exact option argument appears in an option position
	 * (before any `--` delimiter, and before the first positional argument
	 * when strict args mode is enabled).
	 *
	 * @param array<int, string> $wp_args     CLI arguments after any leading `@alias` has been stripped.
	 * @param string             $target      Exact option argument to look for (e.g. `--alias=prod`).
	 * @param bool               $strict_mode Whether WP_CLI_STRICT_ARGS_MODE is active.
	 * @return bool
	 */
	private static function has_ssh_option_arg( array $wp_args, string $target, bool $strict_mode ): bool {
		foreach ( $wp_args as $arg ) {
			if ( '--' === $arg ) {
				return false;
			}

			if ( $strict_mode && ! self::is_option_arg( $arg ) ) {
				return false;
			}

			if ( $arg === $target ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Filter CLI arguments for forwarding over SSH.
	 *
	 * Strips local routing options (`--ssh`, `--ssh-args`, `--[no-]ssh-binary`,
	 * `--alias=`) and `--[no-]trust-project-config` in option positions while
	 * preserving literal operands after `--` (and command-local options after
	 * the first positional argument in strict mode).
	 *
	 * `--trust-project-config` must never reach the remote instance as a runtime
	 * option: an older remote rejects it as an unknown parameter, and a remote at
	 * this version would take it as a blanket approval of whatever project config
	 * lives on the remote.
	 *
	 * @param array<int, string> $wp_args     CLI arguments after any leading `@alias` has been stripped.
	 * @param bool               $strict_mode Whether WP_CLI_STRICT_ARGS_MODE is active.
	 * @return array<int, string> Filtered arguments to forward to the remote WP-CLI process.
	 */
	private static function filter_ssh_args( array $wp_args, bool $strict_mode ): array {
		$forwarded       = [];
		$end_of_options  = false;
		$seen_positional = false;

		foreach ( $wp_args as $arg ) {
			if ( $end_of_options ) {
				$forwarded[] = $arg;
				continue;
			}

			if ( '--' === $arg ) {
				$end_of_options = true;
				$forwarded[]    = $arg;
				continue;
			}

			if ( ! self::is_option_arg( $arg ) ) {
				$seen_positional = true;
				$forwarded[]     = $arg;
				continue;
			}

			$is_runtime_flag = ! $strict_mode || ! $seen_positional;

			if ( $is_runtime_flag && preg_match( '#^--(?:ssh(?:-args|-binary)?(?:=|$)|no-ssh-binary$|alias=|(?:no-)?trust-project-config(?:=|$))#', $arg ) ) {
				continue;
			}

			$forwarded[] = $arg;
		}

		return $forwarded;
	}

	/**
	 * @param array<int|string, mixed> $aliases
	 */
	private function run_alias_group( array $aliases ): void {
		Utils\check_proc_available( 'group alias' );

		$php_bin = escapeshellarg( Utils\get_php_binary() );

		/**
		 * @var string[] $argv
		 */
		$argv = $GLOBALS['argv'];

		$script_path = escapeshellarg( $argv[0] );

		$wp_cli_config_path = (string) getenv( 'WP_CLI_CONFIG_PATH' );

		if ( $wp_cli_config_path ) {
			$config_path = $wp_cli_config_path;
		} else {
			$config_path = Path::get_home_dir() . '/.wp-cli/config.yml';
		}

		// Forward raw CLI arguments (excluding the group alias and global --quiet)
		// so each subprocess preserves global vs. local flag positions and values
		// (such as distinct global and local `--context` flags).
		$forwarded_args = self::filter_alias_group_args(
			array_slice( $argv, 1 ),
			(bool) getenv( 'WP_CLI_STRICT_ARGS_MODE' )
		);
		$forwarded_str  = implode( ' ', array_map( 'escapeshellarg', $forwarded_args ) );
		$cmd_suffix     = '' !== $forwarded_str ? ' ' . $forwarded_str : '';

		// Check if parallel execution is enabled via environment variable.
		$parallel = (bool) Utils\get_env_or_config( 'WP_CLI_ALIAS_GROUPS_PARALLEL' );

		// Read STDIN once upfront so every subprocess in the group receives the
		// same input.  When STDIN is a pipe (e.g. `cat file.php | wp @group eval-file -`)
		// only the first subprocess would otherwise consume the stream; subsequent
		// ones would see an immediate EOF.
		$stdin_stream = null;
		if ( Utils\has_stdin() ) {
			// Spool STDIN into a temporary, rewindable stream so it can be
			// replayed to each subprocess without holding it all in memory.
			$stdin_stream = fopen( 'php://temp/maxmemory:5242880', 'w+' ); // 5MB in-memory, then disk.
			if ( false === $stdin_stream ) {
				$stdin_stream = null;
			} else {
				$result = stream_copy_to_stream( STDIN, $stdin_stream );
				if ( false === $result || 0 === $result ) {
					fclose( $stdin_stream );
					$stdin_stream = null;
				} else {
					rewind( $stdin_stream );
				}
			}
		}

		if ( $parallel ) {
			// Run aliases in parallel.
			// Note: Output from multiple processes will be interleaved and non-deterministic.
			$procs = [];
			foreach ( $aliases as $alias ) {
				$alias_str = is_scalar( $alias ) ? (string) $alias : '';
				WP_CLI::log( '@' . $alias_str );
				$full_command              = "{$php_bin} {$script_path} --alias=" . escapeshellarg( $alias_str ) . $cmd_suffix;
				$pipes                     = [];
				$stdin_spec                = null !== $stdin_stream ? [ 'pipe', 'r' ] : STDIN;
				$env                       = getenv();
				$env['WP_CLI_CONFIG_PATH'] = $config_path;

				fflush( STDOUT );
				fflush( STDERR );

				$proc = Utils\proc_open_compat( $full_command, [ $stdin_spec, STDOUT, STDERR ], $pipes, null, $env );

				if ( $proc ) {
					if ( null !== $stdin_stream ) {
						rewind( $stdin_stream );
						stream_copy_to_stream( $stdin_stream, $pipes[0] );
						fclose( $pipes[0] );
					}
					$procs[] = $proc;
				}
			}

			// Wait for all processes to complete.
			foreach ( $procs as $proc ) {
				proc_close( $proc );
			}
		} else {
			// Run aliases sequentially (original behavior).
			foreach ( $aliases as $alias ) {
				$alias_str = is_scalar( $alias ) ? (string) $alias : '';
				WP_CLI::log( '@' . $alias_str );
				$full_command              = "{$php_bin} {$script_path} --alias=" . escapeshellarg( $alias_str ) . $cmd_suffix;
				$pipes                     = [];
				$stdin_spec                = null !== $stdin_stream ? [ 'pipe', 'r' ] : STDIN;
				$env                       = getenv();
				$env['WP_CLI_CONFIG_PATH'] = $config_path;

				fflush( STDOUT );
				fflush( STDERR );

				$proc = Utils\proc_open_compat( $full_command, [ $stdin_spec, STDOUT, STDERR ], $pipes, null, $env );

				if ( $proc ) {
					if ( null !== $stdin_stream ) {
						rewind( $stdin_stream );
						stream_copy_to_stream( $stdin_stream, $pipes[0] );
						fclose( $pipes[0] );
					}
					proc_close( $proc );
				}
			}
		}

		if ( null !== $stdin_stream ) {
			fclose( $stdin_stream );
		}
	}

	private function set_alias( string $alias ): void {
		/** @var array<string, mixed> $alias_config */
		$alias_config = (array) $this->aliases[ $alias ];
		// Merge alias config into the current config, then re-apply CLI runtime args only for
		// keys overridden by the alias so runtime values still take precedence over alias config.
		$this->config = array_merge( $this->config, $alias_config );
		foreach ( array_intersect_key( $this->runtime_config, $alias_config ) as $key => $value ) {
			$this->config[ $key ] = $value;
		}
	}

	/**
	 * @return void
	 */
	public function start() {
		// Enable PHP error reporting to stderr if testing. Will need to be re-enabled after WP loads.
		if ( getenv( 'BEHAT_RUN' ) ) {
			$this->enable_error_reporting();
		}

		WP_CLI::debug( $this->system_config_path_debug, 'bootstrap' );
		WP_CLI::debug( $this->global_config_path_debug, 'bootstrap' );
		WP_CLI::debug( $this->project_config_path_debug, 'bootstrap' );
		WP_CLI::debug(
			'argv: ' . implode(
				' ',
				array_map(
					function ( $v ) {
						return is_scalar( $v ) ? (string) $v : '';
					},
					is_array( $GLOBALS['argv'] ) ? $GLOBALS['argv'] : []
				)
			),
			'bootstrap'
		);

		$alias_flag = $this->runtime_config['alias'] ?? null;
		if ( true === $alias_flag || '' === $alias_flag ) {
			WP_CLI::error( 'The --alias parameter cannot be empty when provided.' );
		}

		if ( null !== $this->alias ) {
			if ( 'all' === $this->alias && ! isset( $this->aliases['all'] ) ) {
				WP_CLI::error( "Cannot use 'all' when no aliases are registered." );
			}

			if ( 'all' === $this->alias && is_string( $this->aliases['all'] ) ) {
				$aliases = [];
				foreach ( $this->aliases as $name => $alias_config ) {
					if ( 'all' === $name ) {
						continue;
					}
					// Skip group aliases, whose members are already in the list, but still report invalid members.
					if ( is_array( $alias_config ) && isset( $alias_config[0] ) ) {
						/** @var array<string> $alias_config */
						$invalid = array_diff( $alias_config, array_keys( $this->aliases ) );
						if ( ! empty( $invalid ) ) {
							WP_CLI::warning( "Group '@{$name}' contains one or more invalid aliases: @" . implode( ', @', $invalid ) );
						}
						continue;
					}
					$aliases[] = $name;
				}
				$this->run_alias_group( $aliases );
				// phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- Normal top-level runner exit after running alias group.
				exit;
			}

			if ( ! array_key_exists( $this->alias, $this->aliases ) ) {
				$error_msg  = "Alias '{$this->alias}' not found.";
				$suggestion = Utils\get_suggestion( (string) $this->alias, array_keys( $this->aliases ), 2 );
				if ( $suggestion ) {
					$error_msg .= PHP_EOL . "Did you mean '{$suggestion}'?";
				}
				WP_CLI::error( $error_msg );
			}
			// Numerically indexed means a group of aliases
			if ( is_array( $this->aliases[ $this->alias ] ) && isset( $this->aliases[ $this->alias ][0] ) ) {
				/** @var array<string> $group_aliases */
				$group_aliases = $this->aliases[ $this->alias ];
				$all_aliases   = array_keys( $this->aliases );
				$diff          = array_diff( $group_aliases, $all_aliases );
				if ( ! empty( $diff ) ) {
					WP_CLI::error(
						"Group '@{$this->alias}' contains one or more invalid aliases: " . implode(
							', ',
							array_map(
								function ( $alias ) {
									return '@' . $alias;
								},
								$diff
							)
						)
					);
				}
				$this->run_alias_group( $group_aliases );
				// phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- Normal top-level runner exit after running alias group.
				exit;
			}

			$this->set_alias( $this->alias );
		}

		if ( empty( $this->arguments ) ) {
			$this->arguments[] = 'help';
		}

		if ( $this->config['ssh'] ) {
			// Don't recurse if SSH came from config file and we're already in an SSH/container session.
			// Still allow SSH if it was explicitly passed via --ssh= on the CLI (present in runtime_config).
			$ssh_from_cli = isset( $this->runtime_config['ssh'] ) && '' !== $this->runtime_config['ssh'];
			if ( getenv( 'WP_CLI_SSH_RUN' ) && ! $ssh_from_cli ) {
				$this->config['ssh'] = false;
				WP_CLI::debug( 'Skipping SSH from config file: already running inside an SSH/container session. Use the `--ssh` flag to override.', 'bootstrap' );
			}
		}

		// Protect 'cli info' from most of the runtime,
		// except when the command will be run over SSH
		if ( 'cli' === $this->arguments[0] && ! empty( $this->arguments[1] ) && 'info' === $this->arguments[1] && ! $this->config['ssh'] ) {
			$this->run_command_and_exit();
		}

		if ( isset( $this->config['http'] ) && ! class_exists( '\WP_REST_CLI\Runner' ) ) {
			WP_CLI::error( "RESTful WP-CLI needs to be installed. Try 'wp package install wp-cli/restful'." );
		}

		if ( $this->config['ssh'] ) {
			$this->run_ssh_command( is_string( $this->config['ssh'] ) ? $this->config['ssh'] : '' );
			return;
		}

		// Log WP-CLI HTTP requests
		WP_CLI::add_hook(
			'http_request_options',
			static function ( $options, $method, $url ) {
				WP_CLI::debug( sprintf( 'HTTP %s request to %s', $method, $url ), 'http' );
				return $options;
			}
		);

		// Handle --path parameter
		self::set_wp_root( $this->find_wp_root() );

		// First try at showing man page - if help command and either haven't found 'version.php' or 'wp-config.php' (so won't be loading WP & adding commands) or help on subcommand.
		if ( $this->cmd_starts_with( [ 'help' ] )
			&& ( ! $this->wp_exists()
				|| ! Utils\locate_wp_config()
				|| count( $this->arguments ) > 2
			) ) {
			$cmd_args = array_slice( $this->arguments, 1 );
			$r        = $this->find_command_to_run( $cmd_args, 'none' );

			if ( is_array( $r ) ) {
				$this->auto_check_update();
				$this->run_command( $this->arguments, $this->assoc_args );
			}
			// Help wasn't run or didn't exit, so the command wasn't resolved at this stage.
		}

		// Handle --url parameter
		$url = self::guess_url( $this->config );
		if ( $url ) {
			WP_CLI::set_url( $url );
		}

		// Handle --assume-https parameter
		if ( ! empty( $this->config['assume-https'] ) ) {
			/**
			 * @var array{HTTPS: string|int} $_SERVER
			 */
			if ( ! isset( $_SERVER['HTTPS'] ) ) {
				$_SERVER['HTTPS'] = 'on';
			} else {
				$https_value = strtolower( (string) $_SERVER['HTTPS'] );
				if ( 'on' !== $https_value && '1' !== $https_value ) {
					$_SERVER['HTTPS'] = 'on';
				}
			}
		}

		$this->do_early_invoke( 'before_wp_load' );

		// Second try at showing man page for help commands.
		if ( $this->cmd_starts_with( [ 'help' ] )
			&& ( ! $this->wp_exists()
				|| ! Utils\locate_wp_config()
				|| count( $this->arguments ) > 2
			) ) {
			$cmd_args    = array_slice( $this->arguments, 1 );
			$autocorrect = ( ! $this->wp_exists() || ! Utils\locate_wp_config() ) ? $this->get_autocorrect_mode() : 'none';
			$r           = $this->find_command_to_run( $cmd_args, $autocorrect );

			if ( is_array( $r ) ) {
				// `::find_command_to_run()` modifies `$this->arguments`.
				// @phpstan-ignore booleanNot.alwaysFalse
				if ( ! $this->cmd_starts_with( [ 'help' ] ) ) {
					$this->arguments = array_merge( [ 'help' ], $this->arguments );
				}
				$this->auto_check_update();
				$this->run_command( $this->arguments, $this->assoc_args );
			}
		}

		$this->check_wp_version();

		if ( $this->cmd_starts_with( [ 'config', 'create' ] ) ) {
			$this->run_command_and_exit();
		}

		if ( ! Utils\locate_wp_config() ) {
			WP_CLI::error(
				"'wp-config.php' not found.\n" .
				'Either create one manually or use `wp config create`.'
			);
		}

		/*
		 * Set the MySQLi error reporting off because WordPress handles its own.
		 * This is due to the default value change from `MYSQLI_REPORT_OFF`
		 * to `MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT` in PHP 8.1.
		 */
		if ( function_exists( 'mysqli_report' ) ) {
			mysqli_report( 0 ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_report
		}

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Declaring WP native constants.

		if ( $this->cmd_starts_with( [ 'core', 'is-installed' ] )
			|| $this->cmd_starts_with( [ 'core', 'update-db' ] ) ) {
			define( 'WP_INSTALLING', true );
		}

		if (
			count( $this->arguments ) >= 2 &&
			'core' === $this->arguments[0] &&
			in_array( $this->arguments[1], [ 'install', 'multisite-install' ], true )
		) {
			define( 'WP_INSTALLING', true );

			// We really need a URL here
			if ( ! isset( $_SERVER['HTTP_HOST'] ) ) {
				$url = 'https://example.com';
				WP_CLI::set_url( $url );
			}

			if ( 'multisite-install' === $this->arguments[1] && $url ) {
				// need to fake some globals to skip the checks in wp-includes/ms-settings.php
				$url_parts = Utils\parse_url( $url );
				if ( is_array( $url_parts ) ) {
					self::fake_current_site_blog( $url_parts );

					if ( ! defined( 'COOKIEHASH' ) ) {
						define( 'COOKIEHASH', md5( (string) ( $url_parts['host'] ?? '' ) ) );
					}
				}
			}
		}

		if ( $this->cmd_starts_with( [ 'import' ] ) ) {
			define( 'WP_LOAD_IMPORTERS', true );
			define( 'WP_IMPORTING', true );
		}

		if ( $this->cmd_starts_with( [ 'cron', 'event', 'run' ] ) ) {
			define( 'DOING_CRON', true );
		}
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

		$this->load_wordpress();

		$this->run_command_and_exit();
	}

	/**
	 * Load WordPress, if it hasn't already been loaded
	 *
	 * @return void
	 */
	public function load_wordpress() {
		static $wp_cli_is_loaded;
		// Globals not explicitly globalized in WordPress
		global $site_id, $wpdb, $public, $current_site, $current_blog, $path, $shortcode_tags;

		if ( ! empty( $wp_cli_is_loaded ) ) {
			return;
		}

		$wp_cli_is_loaded = true;

		// Handle --context flag.
		$this->context_manager->switch_context( $this->config );

		WP_CLI::debug( 'Begin WordPress load', 'bootstrap' );

		/**
		 * Action triggered right before loading WordPress.
		 */
		WP_CLI::do_hook( 'before_wp_load' );

		$this->check_wp_version();

		$wp_config_path = Utils\locate_wp_config();
		if ( ! $wp_config_path ) {
			WP_CLI::error(
				"'wp-config.php' not found.\n" .
				'Either create one manually or use `wp config create`.'
			);
		}

		WP_CLI::debug( 'wp-config.php path: ' . $wp_config_path, 'bootstrap' );

		/**
		 * Action triggered right before loading wp-config.php.
		 */
		WP_CLI::do_hook( 'before_wp_config_load' );

		// Record autoloaders registered before wp-config.php so any autoloaders
		// added during eval() can be kept behind WP-CLI's own autoloaders.
		$wp_cli_pre_config_autoloaders = spl_autoload_functions() ?: [];

		// Load wp-config.php code, in the global scope
		$wp_cli_original_defined_vars = get_defined_vars();

		eval( $this->get_wp_config_code() ); // phpcs:ignore Squiz.PHP.Eval.Discouraged

		foreach ( get_defined_vars() as $key => $var ) {
			if ( array_key_exists( $key, $wp_cli_original_defined_vars ) || 'wp_cli_original_defined_vars' === $key ) {
				continue;
			}

			// phpcs:ignore PHPCompatibility.Variables.ForbiddenGlobalVariableVariable.NonBareVariableFound
			global ${$key};
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			${$key} = $var;
		}

		$wp_config_autoloaders = array_values(
			array_filter(
				spl_autoload_functions() ?: [],
				static function ( $autoloader ) use ( $wp_cli_pre_config_autoloaders ) {
					return ! in_array( $autoloader, $wp_cli_pre_config_autoloaders, true );
				}
			)
		);

		if ( ! empty( $wp_config_autoloaders ) ) {
			// Restore WP-CLI autoloaders ahead of any autoloaders registered
			// during wp-config.php so early commands (e.g. `after_wp_config_load`)
			// and WordPress bootstrap do not load stale copies of WP-CLI's classes.
			self::restore_autoloaders( $wp_cli_pre_config_autoloaders );
		}

		$this->maybe_update_url_from_domain_constant();

		/**
		 * Action triggered right after loading wp-config.php.
		 */
		WP_CLI::do_hook( 'after_wp_config_load' );
		$this->do_early_invoke( 'after_wp_config_load' );

		// Prevent error notice from wp_guess_url() when core isn't installed
		if ( $this->cmd_starts_with( [ 'core', 'is-installed' ] )
			&& ! defined( 'COOKIEHASH' ) ) {
			define( 'COOKIEHASH', md5( 'wp-cli' ) );
		}

		// Load WP-CLI utilities
		require WP_CLI_ROOT . '/php/utils-wp.php';

		// Set up WordPress bootstrap actions and filters
		$this->setup_bootstrap_hooks();

		// Load Core, mu-plugins, plugins, themes etc.

		if ( $this->cmd_starts_with( [ 'help' ] ) ) {
			// Hack: define `WP_DEBUG` and `WP_DEBUG_DISPLAY` to get `wpdb::bail()` to `wp_die()`.
			if ( ! defined( 'WP_DEBUG' ) ) {
				define( 'WP_DEBUG', true );
			}
			if ( ! defined( 'WP_DEBUG_DISPLAY' ) ) {
				define( 'WP_DEBUG_DISPLAY', true );
			}
		}

		// For multisite, set a pseudo WP_Screen to make is_admin() return true.
		// This ensures ms_not_installed() shows detailed error messages instead of
		// the generic "Error establishing a database connection" message.
		if ( $this->is_multisite() ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional temporary override for error messaging.
			$GLOBALS['current_screen'] = new class() {
				public function in_admin(): bool {
					return true;
				}
			};

			WP_CLI::add_wp_hook(
				'ms_loaded',
				static function () {
					// Clean up the pseudo screen object after the network has loaded
					if ( isset( $GLOBALS['current_screen'] ) && ! ( $GLOBALS['current_screen'] instanceof \WP_Screen ) ) {
						unset( $GLOBALS['current_screen'] );
					}
				}
			);
		}

		// Load WordPress Core's Requests autoloader (or fall back to the bundled
		// version) now that WordPress is actually being loaded.
		if ( ! RequestsLibrary::register_wp_core_autoloader( ABSPATH ) ) {
			RequestsLibrary::register_bundled_autoloader();
		}

		// Save the current WP-CLI autoloaders (excluding any registered during
		// wp-config.php) so they can be restored after WordPress loads. This
		// ensures that WP-CLI and package autoloaders take precedence over
		// autoloaders registered by wp-config.php or plugins.
		$wp_cli_autoloaders = spl_autoload_functions() ?: [];
		if ( ! empty( $wp_config_autoloaders ) ) {
			$wp_cli_autoloaders = array_values(
				array_filter(
					$wp_cli_autoloaders,
					static function ( $autoloader ) use ( $wp_config_autoloaders ) {
						return ! in_array( $autoloader, $wp_config_autoloaders, true );
					}
				)
			);
			self::restore_autoloaders( $wp_cli_autoloaders );
		}

		$this->is_loading_wordpress = true;

		require ABSPATH . 'wp-settings.php';

		// Load all the admin APIs, for convenience
		require ABSPATH . 'wp-admin/includes/admin.php';

		$this->is_loading_wordpress = false;

		// Restore WP-CLI autoloaders to the front of the stack so they take
		// precedence over autoloaders registered during wp-config.php or
		// wp-settings.php loading.
		self::restore_autoloaders( $wp_cli_autoloaders );

		WP_CLI::add_wp_hook(
			'filesystem_method',
			static function () {
				return 'direct';
			},
			99
		);

		// Re-enforce debug mode settings after WP finishes loading, since wp-admin/includes/admin.php
		// and other late-loading files may reset error_reporting, display_errors, or log_errors.
		Utils\wp_debug_mode();

		WP_CLI::debug( 'Loaded WordPress', 'bootstrap' );

		/**
		 * Action triggered right after loading WordPress.
		 */
		WP_CLI::do_hook( 'after_wp_load' );
	}

	/**
	 * Restore previously registered autoloaders to the front of the stack.
	 *
	 * Preserves the relative order of the provided autoloaders while skipping
	 * any that were unregistered in the meantime so one-shot autoloaders are
	 * not resurrected.
	 *
	 * @param array<int, callable> $autoloaders Autoloaders to move to the front.
	 * @return void
	 */
	private static function restore_autoloaders( array $autoloaders ): void {
		$current_autoloaders = spl_autoload_functions() ?: [];
		foreach ( array_reverse( $autoloaders ) as $autoloader ) {
			if ( ! in_array( $autoloader, $current_autoloaders, true ) ) {
				continue;
			}
			spl_autoload_unregister( $autoloader );
			spl_autoload_register( $autoloader, true, true );
		}
	}

	/**
	 * @param array<string, int|string> $url_parts
	 */
	private static function fake_current_site_blog( array $url_parts ): void {
		global $current_site, $current_blog;

		if ( ! isset( $url_parts['path'] ) ) {
			$url_parts['path'] = '/';
		}

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional override.
		$current_site = (object) [
			'id'            => 1,
			'blog_id'       => 1,
			'domain'        => $url_parts['host'],
			'path'          => $url_parts['path'],
			'cookie_domain' => $url_parts['host'],
			'site_name'     => 'WordPress',
		];

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional override.
		$current_blog = (object) [
			'blog_id'  => 1,
			'site_id'  => 1,
			'domain'   => $url_parts['host'],
			'path'     => $url_parts['path'],
			'public'   => '1',
			'archived' => '0',
			'mature'   => '0',
			'spam'     => '0',
			'deleted'  => '0',
			'lang_id'  => '0',
		];
	}

	/**
	 * Called after wp-config.php is eval'd, to potentially reset `--url`
	 */
	private function maybe_update_url_from_domain_constant(): void {
		if ( ! empty( $this->config['url'] ) || ! empty( $this->config['blog'] ) ) {
			return;
		}

		if ( defined( 'DOMAIN_CURRENT_SITE' ) ) {
			$url = DOMAIN_CURRENT_SITE;
			if ( defined( 'PATH_CURRENT_SITE' ) ) {
				$url .= PATH_CURRENT_SITE;
			}
			WP_CLI::set_url( $url );
		}
	}

	/**
	 * Set up hooks meant to run during the WordPress bootstrap process
	 */
	private function setup_bootstrap_hooks(): void {

		if ( $this->config['skip-plugins'] ) {
			$this->setup_skip_plugins_filters();
		}

		if ( $this->config['skip-themes'] ) {
			WP_CLI::add_wp_hook( 'setup_theme', [ $this, 'action_setup_theme_wp_cli_skip_themes' ], 999 );
		}

		// Set the locale if configured
		if ( ! empty( $this->config['locale'] ) ) {
			$locale = $this->config['locale'];
			WP_CLI::add_wp_hook(
				'locale',
				static function () use ( $locale ) {
					return $locale;
				},
				PHP_INT_MAX,
				0
			);
		}

		// Log WordPress HTTP API requests
		WP_CLI::add_wp_hook(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				$method = isset( $args['method'] ) ? $args['method'] : 'GET';
				WP_CLI::debug( sprintf( 'HTTP %s request to %s', $method, $url ), 'http' );
				return $response;
			},
			10,
			3
		);

		if ( $this->cmd_starts_with( [ 'help' ] ) ) {
			// Try to trap errors on help.
			$help_handler = [ $this, 'help_wp_die_handler' ]; // Avoid any cross PHP version issues by not using $this in anon function.
			WP_CLI::add_wp_hook(
				'wp_die_handler',
				function () use ( $help_handler ) {
					return $help_handler;
				}
			);
		} else {
			WP_CLI::add_wp_hook(
				'wp_die_handler',
				static function () {
					return '\WP_CLI\Utils\wp_die_handler';
				}
			);
		}

		// Prevent code from performing a redirect
		WP_CLI::add_wp_hook(
			'wp_redirect',
			function ( $location ) {
				ob_start();
				debug_print_backtrace();
				$backtrace = (string) ob_get_clean();

				$message = sprintf(
					'Some code is trying to do a URL redirect. Backtrace: %s',
					$backtrace
				);

				if ( Context::ADMIN === $this->context_manager->get_context() ) {
					WP_CLI::debug( $message, 'bootstrap' );
				} else {
					WP_CLI::warning( $message );
				}

				// Plugins usually call `exit` right after redirecting. If that happens
				// while WordPress is loading, WP-CLI would otherwise stop silently.
				// Keep the most recent redirect, as that is the one preceding `exit`.
				if ( $this->is_loading_wordpress ) {
					if ( null === $this->bootstrap_redirect ) {
						register_shutdown_function(
							function () {
								$this->handle_exit_after_bootstrap_redirect();
							}
						);
					}

					$this->bootstrap_redirect = [
						'location' => is_string( $location ) ? $location : '',
						'source'   => $this->get_redirect_source( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
					];
				}

				return false;
			}
		);

		WP_CLI::add_wp_hook(
			'nocache_headers',
			static function ( $headers ) {
				// WordPress might be calling nocache_headers() because of a dead db
				global $wpdb;
				if ( ! empty( $wpdb->error ) ) {
					Utils\wp_die_handler( $wpdb->error );
				}
				// Otherwise, WP might be calling nocache_headers() because WP isn't installed
				Utils\wp_not_installed();
				return $headers;
			}
		);

		WP_CLI::add_wp_hook(
			'setup_theme',
			static function () {
				// Polyfill is_customize_preview(), as it is needed by TwentyTwenty to
				// check for starter content.
				if ( ! function_exists( 'is_customize_preview' ) ) {
					// @phpstan-ignore function.inner
					function is_customize_preview(): bool {
						return false;
					}
				}
			},
			0
		);

		// ALTERNATE_WP_CRON might trigger a redirect, which we can't handle
		if ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) {
			WP_CLI::add_wp_hook(
				'muplugins_loaded',
				static function () {
					remove_action( 'init', 'wp_cron' );
				}
			);
		}

		// Get rid of warnings when converting single site to multisite
		if ( defined( 'WP_INSTALLING' ) && $this->is_multisite() ) {
			$values = [
				'ms_files_rewriting'             => null,
				'active_sitewide_plugins'        => [],
				'_site_transient_update_core'    => null,
				'_site_transient_update_themes'  => null,
				'_site_transient_update_plugins' => null,
				'WPLANG'                         => '',
			];
			foreach ( $values as $key => $value ) {
				WP_CLI::add_wp_hook(
					"pre_site_option_$key",
					static function () use ( $values, $key ) {
						return $values[ $key ];
					}
				);
			}
		}

		// Always permit operations against sites, regardless of status
		WP_CLI::add_wp_hook( 'ms_site_check', '__return_true' );

		// Always permit operations against WordPress, regardless of maintenance mode
		WP_CLI::add_wp_hook(
			'enable_maintenance_mode',
			static function () {
				return false;
			}
		);

		// Use our own debug mode handling instead of WP core
		WP_CLI::add_wp_hook(
			'enable_wp_debug_mode_checks',
			static function ( $ret ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WP core hook.
				Utils\wp_debug_mode();
				return false;
			}
		);

		// Never load advanced-cache.php drop-in when WP-CLI is operating
		WP_CLI::add_wp_hook(
			'enable_loading_advanced_cache_dropin',
			static function () {
				return false;
			}
		);

		// In a multisite installation, die if unable to find site given in --url parameter
		if ( $this->is_multisite() ) {
			$run_on_site_not_found = false;
			if ( $this->cmd_starts_with( [ 'cache', 'flush' ] ) ) {
				$run_on_site_not_found = 'cache flush';
			}
			if ( $this->cmd_starts_with( [ 'search-replace' ] ) ) {
				// Table-specified
				// Bits: search-replace <search> <replace> [<table>...]
				// Or not against a specific blog
				if ( count( $this->arguments ) > 3
					|| ! empty( $this->assoc_args['network'] )
					|| ! empty( $this->assoc_args['all-tables'] )
					|| ! empty( $this->assoc_args['all-tables-with-prefix'] ) ) {
					$run_on_site_not_found = 'search-replace';
				}
			}
			if ( $run_on_site_not_found ) {
				WP_CLI::add_wp_hook(
					'ms_site_not_found',
					static function () use ( $run_on_site_not_found ) {
						// esc_sql() isn't yet loaded, but needed.
						if ( 'search-replace' === $run_on_site_not_found ) {
							require_once ABSPATH . WPINC . '/formatting.php';
						}
						// PHP 5.3 compatible implementation of run_command_and_exit().
						$runner = WP_CLI::get_runner();

						$runner->is_loading_wordpress = false;
						$runner->run_command( $runner->arguments, $runner->assoc_args );
						// phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- Normal top-level runner exit after command completion.
						exit;
					},
					1
				);
			}
			WP_CLI::add_wp_hook(
				'ms_site_not_found',
				static function ( $current_site, $domain, $path ) {
					$url       = $domain . $path;
					$message   = $url ? "Site '{$url}' not found." : 'Site not found.';
					$has_param = isset( WP_CLI::get_runner()->config['url'] );
					$has_const = defined( 'DOMAIN_CURRENT_SITE' );
					if ( $has_param ) {
						$explanation = 'Verify `--url=<url>` matches an existing site.';
					} else {
						$explanation = "Define DOMAIN_CURRENT_SITE in 'wp-config.php' or use `--url=<url>` to override.";

						if ( $has_const ) {
							$explanation = 'Verify DOMAIN_CURRENT_SITE matches an existing site or use `--url=<url>` to override.';
						}
					}
					$message .= ' ' . $explanation;
					WP_CLI::error( $message );
				},
				10,
				3
			);

			// Handle ms_network_not_found to provide better error messages
			WP_CLI::add_wp_hook(
				'ms_network_not_found',
				static function ( $domain, $path ) {
					$url      = $domain . $path;
					$message  = $url ? "Network '{$url}' not found." : 'Network not found.';
					$message .= ' Verify the network exists in the database or run `wp core multisite-install`.';
					WP_CLI::error( $message );
				},
				10,
				2
			);
		}

		// The APC cache is not available on the command-line, so bail, to prevent cache poisoning
		WP_CLI::add_wp_hook(
			'muplugins_loaded',
			static function () {
				if ( $GLOBALS['_wp_using_ext_object_cache'] && class_exists( 'APC_Object_Cache' ) ) {
					WP_CLI::warning( 'Running WP-CLI while the APC object cache is activated can result in cache corruption.' );
					WP_CLI::confirm( 'Given the consequences, do you wish to continue?' );
				}
			},
			0
		);

		// Handle --user parameter
		if ( ! defined( 'WP_INSTALLING' ) ) {
			$config = $this->config;
			WP_CLI::add_wp_hook(
				'init',
				static function () use ( $config ) {
					if ( isset( $config['user'] ) ) {
						$fetcher = new Fetchers\User();

						/**
						 * @var string $user
						 */
						$user = $config['user'];

						/**
						 * @var \WP_User $user
						 */
						$user = $fetcher->get_check( $user );
						wp_set_current_user( $user->ID );
					} else {
						add_action( 'init', 'kses_remove_filters', 11 );
					}
				},
				0
			);
		}

		// Avoid uncaught exception when using wp_mail() without defined $_SERVER['SERVER_NAME']
		WP_CLI::add_wp_hook(
			'wp_mail_from',
			static function ( $from_email ) {
				if ( 'wordpress@' === $from_email ) {
					$sitename = strtolower( (string) Utils\parse_url( site_url(), PHP_URL_HOST ) );
					if ( substr( $sitename, 0, 4 ) === 'www.' ) {
						$sitename = substr( $sitename, 4 );
					}
					$from_email = 'wordpress@' . $sitename;
				}
				return $from_email;
			}
		);

		// Set up hook for plugins and themes to conditionally add WP-CLI commands.
		WP_CLI::add_wp_hook(
			'init',
			static function () {
				do_action( 'cli_init' );
			}
		);
	}

	/**
	 * Set up the filters to skip the loaded plugins
	 *
	 * @return void
	 */
	private function setup_skip_plugins_filters() {
		$wp_cli_filter_active_plugins = static function ( $plugins ) {
			/**
			 * @var array<int|string, string> $plugins
			 */
			$skipped_plugins = WP_CLI::get_runner()->config['skip-plugins'];
			if ( true === $skipped_plugins ) {
				return [];
			}
			if ( ! is_array( $plugins ) ) {
				return $plugins;
			}
			foreach ( $plugins as $a => $b ) {
				// active_sitewide_plugins stores plugin name as the key.
				if ( false !== strpos( (string) current_filter(), 'active_sitewide_plugins' ) && Utils\is_plugin_skipped( (string) $a ) ) {
					unset( $plugins[ $a ] );
					// active_plugins stores plugin name as the value.
				} elseif ( false !== strpos( (string) current_filter(), 'active_plugins' ) && Utils\is_plugin_skipped( (string) $b ) ) {
					unset( $plugins[ $a ] );
				}
			}
			// Reindex because active_plugins expects a numeric index.
			if ( false !== strpos( (string) current_filter(), 'active_plugins' ) ) {
				$plugins = array_values( $plugins );
			}
			return $plugins;
		};

		$hooks = [
			'pre_site_option_active_sitewide_plugins',
			'site_option_active_sitewide_plugins',
			'pre_option_active_plugins',
			'option_active_plugins',
		];
		foreach ( $hooks as $hook ) {
			WP_CLI::add_wp_hook( $hook, $wp_cli_filter_active_plugins, 999 );
		}
		WP_CLI::add_wp_hook(
			'plugins_loaded',
			static function () use ( $hooks, $wp_cli_filter_active_plugins ) {
				foreach ( $hooks as $hook ) {
					remove_filter( $hook, $wp_cli_filter_active_plugins, 999 );
				}
			},
			0
		);
	}

	/**
	 * Set up the filters to skip the loaded theme
	 *
	 * @return void
	 */
	public function action_setup_theme_wp_cli_skip_themes() {
		$wp_cli_filter_active_theme = static function ( $value ) {
			$skipped_themes = WP_CLI::get_runner()->config['skip-themes'];
			if ( true === $skipped_themes ) {
				return '';
			}
			if ( is_string( $skipped_themes ) ) {
				$skipped_themes = explode( ',', $skipped_themes );
			} elseif ( ! is_array( $skipped_themes ) ) {
				$skipped_themes = [];
			}

			$checked_value = $value;
			// Always check against the stylesheet value
			// This ensures a child theme can be skipped when template differs
			if ( false !== stripos( (string) current_filter(), 'option_template' ) ) {
				$checked_value = get_option( 'stylesheet' );
			}

			if ( '' === $checked_value || in_array( $checked_value, $skipped_themes, true ) ) {
				return '';
			}
			return $value;
		};
		$hooks                      = [
			'pre_option_template',
			'option_template',
			'pre_option_stylesheet',
			'option_stylesheet',
		];
		foreach ( $hooks as $hook ) {
			add_filter( $hook, $wp_cli_filter_active_theme, 999 );
		}

		// Noop memoization added in WP 6.4.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress core global.
		$GLOBALS['wp_stylesheet_path'] = null;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress core global.
		$GLOBALS['wp_template_path'] = null;

		// Remove theme-related actions not directly tied into the theme lifecycle.
		if ( WP_CLI::get_runner()->config['skip-themes'] ) {
			$theme_related_actions = [
				[ 'init', '_register_theme_block_patterns' ],          // Block patterns registration in WP Core.
				[ 'init', 'gutenberg_register_theme_block_patterns' ], // Block patterns registration in the GB plugin.
			];
			foreach ( $theme_related_actions as $action ) {
				list( $hook, $callback ) = $action;
				remove_action( $hook, $callback );
			}
		}

		// Clean up after the TEMPLATEPATH and STYLESHEETPATH constants are defined
		WP_CLI::add_wp_hook(
			'after_setup_theme',
			static function () use ( $hooks, $wp_cli_filter_active_theme ) {
				foreach ( $hooks as $hook ) {
					remove_filter( $hook, $wp_cli_filter_active_theme, 999 );
				}
				// Noop memoization added in WP 6.4 again.
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress core global.
				$GLOBALS['wp_stylesheet_path'] = null;
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress core global.
				$GLOBALS['wp_template_path'] = null;
			},
			0
		);
	}

	/**
	 * Whether or not this WordPress installation is multisite.
	 *
	 * For use after wp-config.php has loaded, but before the rest of WordPress
	 * is loaded.
	 */
	private function is_multisite(): bool {
		if ( defined( 'MULTISITE' ) ) {
			return MULTISITE; // @phpstan-ignore phpstanWP.wpConstant.fetch
		}

		if ( defined( 'SUBDOMAIN_INSTALL' ) || defined( 'VHOST' ) || defined( 'SUNRISE' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Determine which plugin or theme triggered a redirect.
	 *
	 * @param array<int, array<string, mixed>> $backtrace Backtrace of the `wp_redirect` filter call.
	 * @return string|null Human-readable source, e.g. 'plugin "foo"', or null if unknown.
	 */
	private function get_redirect_source( array $backtrace ) {
		foreach ( $backtrace as $frame ) {
			if ( ! isset( $frame['file'] ) || ! is_string( $frame['file'] ) ) {
				continue;
			}

			$plugin = ShutdownHandler::identify_plugin( $frame['file'] );
			if ( $plugin ) {
				return sprintf( 'plugin "%s"', $plugin );
			}

			$theme = ShutdownHandler::identify_theme( $frame['file'] );
			if ( $theme ) {
				return sprintf( 'theme "%s"', $theme );
			}
		}

		return null;
	}

	/**
	 * Shutdown handler that reports when WordPress exited after a redirect
	 * before the command had a chance to run.
	 *
	 * This typically happens when a plugin redirects on `admin_init` and then
	 * calls `exit`, which would otherwise end the command silently with a
	 * successful exit code.
	 *
	 * @return void
	 */
	private function handle_exit_after_bootstrap_redirect() {
		if ( ! $this->is_loading_wordpress || null === $this->bootstrap_redirect || WP_CLI::is_halting() ) {
			return;
		}

		// Fatal errors are already reported by the ShutdownHandler.
		$error = error_get_last();
		if ( is_array( $error ) && in_array( $error['type'], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ], true ) ) {
			return;
		}

		$message = sprintf(
			'The command did not run because WordPress stopped after a redirect%s%s.',
			'' !== $this->bootstrap_redirect['location'] ? sprintf( ' to "%s"', $this->bootstrap_redirect['location'] ) : '',
			null !== $this->bootstrap_redirect['source'] ? ' triggered by the ' . $this->bootstrap_redirect['source'] : ''
		);

		if ( Context::ADMIN === $this->context_manager->get_context() ) {
			$message .= ' Try running the command again with --context=cli, or use --debug=bootstrap for a backtrace.';
		}

		WP_CLI::error( $message );
	}

	/**
	 * Error handler for `wp_die()` when the command is help to try to trap errors (db connection failure in particular) during WordPress load.
	 *
	 * @param string|\WP_Error $message
	 * @return void
	 */
	public function help_wp_die_handler( $message ) {
		$help_exit_warning = 'Error during WordPress load.';
		if ( $message instanceof WP_Error ) {
			$help_exit_warning = Utils\wp_clean_error_message( $message->get_error_message() );
		} elseif ( is_string( $message ) ) {
			$help_exit_warning = Utils\wp_clean_error_message( $message );
		}
		$this->run_command_and_exit( $help_exit_warning );
	}

	/**
	 * Check whether there's a WP-CLI update available, and suggest update if so.
	 */
	private function auto_check_update(): void {

		// `wp cli update` only works with Phars at this time.
		if ( ! Path::inside_phar() ) {
			return;
		}

		/**
		 * @var array<int, string> $argv
		 */
		$argv = $_SERVER['argv'];

		$existing_phar = (string) realpath( (string) $argv[0] );
		// Phar needs to be writable to be easily updateable.
		if ( ! is_writable( $existing_phar ) || ! is_writable( dirname( $existing_phar ) ) ) {
			return;
		}

		// Only check for update when a human is operating.
		if ( ! function_exists( 'posix_isatty' ) || ! posix_isatty( STDOUT ) ) {
			return;
		}

		// Allow hosts and other providers to disable automatic check update.
		if ( Utils\get_env_or_config( 'WP_CLI_DISABLE_AUTO_CHECK_UPDATE' ) ) {
			return;
		}

		// Permit configuration of number of days between checks.
		$days_between_checks = Utils\get_env_or_config( 'WP_CLI_AUTO_CHECK_UPDATE_DAYS' );
		if ( false === $days_between_checks ) {
			$days_between_checks = 1;
		}

		$cache     = WP_CLI::get_cache();
		$cache_key = 'wp-cli-update-check';
		// Bail early on the first check, so we don't always check on an unwritable cache.
		if ( ! $cache->has( $cache_key ) ) {
			$cache->write( $cache_key, (string) time() );
			return;
		}

		// Bail if last check is still within our update check time period.
		$last_check = (int) $cache->read( $cache_key );
		if ( ( time() - ( 24 * 60 * 60 * (int) $days_between_checks ) ) < $last_check ) {
			return;
		}

		// In case the operation fails, ensure the timestamp has been updated.
		$cache->write( $cache_key, (string) time() );

		// Check whether any updates are available.
		// Use exit_error => false so that any HTTP/network errors do not fail the user's command.
		$result = WP_CLI::runcommand(
			'cli check-update --format=count',
			[
				'launch'     => false,
				'exit_error' => false,
				'return'     => 'all',
			]
		);
		if ( ! is_object( $result ) || $result->return_code ) {
			WP_CLI::debug( 'Background update check failed: ' . ( is_object( $result ) ? $result->stderr : '' ), 'auto-update' );
			return;
		}
		$count = $result->stdout;
		if ( ! $count ) {
			return;
		}

		// Looks like an update is available, so let's prompt to update.
		$update_args = [];
		// Allow skipping the confirmation prompt via environment variable.
		if ( Utils\get_env_or_config( 'WP_CLI_AUTO_UPDATE_PROMPT' ) === 'no' ) {
			$update_args['yes'] = true;
		}

		// Get the current Phar's modification time before the update.
		$phar_mtime_before = filemtime( $existing_phar );

		WP_CLI::run_command( [ 'cli', 'update' ], $update_args );

		// Check if the Phar was actually updated by comparing modification times.
		clearstatcache( true, $existing_phar );
		$phar_mtime_after = filemtime( $existing_phar );
		if ( $phar_mtime_after > $phar_mtime_before ) {
			// After update, re-execute the original command with the new Phar.
			$this->rerun_command_after_update();
		}
	}

	/**
	 * Re-execute the original command with the updated Phar.
	 *
	 * This method is called after a successful auto-update to transparently
	 * continue with the user's original command using the new Phar version.
	 */
	private function rerun_command_after_update(): void {
		/**
		 * @var string[] $original_args
		 */
		$original_args = array_slice( (array) $GLOBALS['argv'], 1 );

		// Skip re-execution if the original command was a CLI command
		// to avoid infinite loops or redundant execution.
		// Use $this->arguments instead of $original_args to properly handle aliases.
		if ( ! empty( $this->arguments ) && 'cli' === $this->arguments[0] ) {
			// phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- Top-level runner exit after Phar auto-update.
			exit( 0 );
		}

		// Skip re-execution if there are no arguments (just running `wp` with no command).
		if ( empty( $original_args ) ) {
			// phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- Top-level runner exit after Phar auto-update.
			exit( 0 );
		}

		/**
		 * @var string[] $argv
		 */
		$argv = $_SERVER['argv'];

		// Get the path to the current (now updated) Phar.
		$phar_path = realpath( $argv[0] );
		if ( false === $phar_path ) {
			WP_CLI::error( 'Failed to determine the path to the WP-CLI Phar.' );
		}

		// Build the command to re-execute.
		$php_binary   = Utils\get_php_binary();
		$escaped_args = array_map( 'escapeshellarg', $original_args );
		$command      = sprintf(
			'%s %s %s',
			escapeshellarg( $php_binary ),
			escapeshellarg( $phar_path ),
			implode( ' ', $escaped_args )
		);

		WP_CLI::debug( 'Re-executing command after update.', 'bootstrap' );

		// Execute the command and pass through the exit code.
		passthru( $command, $exit_code );
		// phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- Propagates re-executed Phar exit code at top level.
		exit( $exit_code );
	}

	/**
	 * Get a suggestion on similar (sub)commands when the user entered an
	 * unknown (sub)command.
	 *
	 * @param string                $entry        User entry that didn't match an
	 *                                            existing command.
	 * @param CompositeCommand|null $root_command Root command to start search for
	 *                                            suggestions at.
	 *
	 * @return string Suggestion that fits the user entry, or an empty string.
	 */
	private function get_subcommand_suggestion( $entry, $root_command = null ) {
		$commands = [];
		if ( ( $root_command instanceof CompositeCommand ) === false ) {
			$root_command = WP_CLI::get_root_command();
		}
		$this->enumerate_commands( $root_command, $commands );

		return Utils\get_suggestion( $entry, $commands, 2 );
	}

	/**
	 * Recursive method to enumerate all known commands.
	 *
	 * @param CompositeCommand   $command Composite command to recurse over.
	 * @param array<int, string> $list    Reference to list accumulating results.
	 * @param string             $parent  Parent command to use as prefix.
	 */
	private function enumerate_commands( CompositeCommand $command, array &$list, $parent = '' ): void {
		foreach ( $command->get_subcommands() as $subcommand ) {
			$command_string = empty( $parent )
				? $subcommand->get_name()
				: "{$parent} {$subcommand->get_name()}";

			$list[] = $command_string;

			if ( $subcommand instanceof CompositeCommand ) {
				$this->enumerate_commands( $subcommand, $list, $command_string );
			}
		}
	}

	/**
	 * Enables (almost) full PHP error reporting to stderr.
	 */
	private function enable_error_reporting(): void {
		// Don't enable E_DEPRECATED, as old versions of WP trigger deprecation notices on newer versions of PHP.
		// This applies however reporting all errors is configured, so that `-1` and `E_ALL` behave the same.
		error_reporting( E_ALL & ~E_DEPRECATED );
		ini_set( 'display_errors', 'stderr' ); // phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed
	}
}
