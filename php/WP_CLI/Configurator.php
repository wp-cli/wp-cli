<?php

namespace WP_CLI;

use Mustangostang\Spyc;
use SplFileInfo;

/**
 * Handles file- and runtime-based configuration values.
 *
 * @phpstan-import-type GlobalConfig from \WP_CLI
 *
 * @package WP_CLI
 */
class Configurator {

	/**
	 * Configurator argument specification.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $spec;

	/**
	 * Values for keys defined in Configurator spec.
	 *
	 * @var array<string, mixed>
	 */
	private $config = [];

	/**
	 * Extra config values not specified in spec.
	 *
	 * @var array<string, mixed>
	 */
	private $extra_config = [];

	/**
	 * Any aliases defined in config files.
	 *
	 * @var array<string, array<int|string, mixed>>
	 */
	private $aliases = [];

	/**
	 * Raw aliases without environment variable interpolation.
	 *
	 * @var array<string, array<int|string, mixed>>
	 */
	private $raw_aliases = [];

	/**
	 * Regex pattern used to define an alias.
	 *
	 * @var string
	 */
	const ALIAS_REGEX = '^@[A-Za-z0-9-_\.\-]+$';

	/**
	 * Arguments that can be used in an alias.
	 *
	 * Note: Connection settings ('ssh', 'ssh-args', 'proxyjump', 'key')
	 * defined at the root level also act as defaults for aliases.
	 *
	 * @var array<int, string>
	 */
	private static $alias_spec = [
		'user',
		'url',
		'path',
		'ssh',
		'ssh-args',
		'http',
		'proxyjump',
		'key',
		'ssh_config',
	];

	/**
	 * @param string $path Path to config spec file.
	 */
	public function __construct( $path ) {
		$this->load_config_spec( $path );

		$defaults = [
			'runtime'  => false,
			'file'     => false,
			'synopsis' => '',
			'default'  => null,
			'multiple' => false,
		];

		foreach ( $this->spec as $key => &$details ) {
			$details = array_merge( $defaults, $details );

			$this->config[ $key ] = $details['default'];
		}

		$env_files = self::get_env_require_files();

		if ( ! empty( $env_files ) ) {
			if ( ! isset( $this->config['require'] ) ) {
				$this->config['require'] = [];
			}
			$require                 = is_array( $this->config['require'] ) ? array_map(
				function ( $v ) {
					return is_scalar( $v ) ? (string) $v : '';
				},
				$this->config['require']
			) : [];
			$this->config['require'] = array_unique( array_merge( $env_files, $require ) );
		}
	}

	/**
	 * Get the files to load that were passed through the `WP_CLI_REQUIRE`
	 * environment variable.
	 *
	 * @return array<int, string> Paths as given in the environment variable.
	 */
	public static function get_env_require_files() {
		$env_files = getenv( 'WP_CLI_REQUIRE' );

		if ( ! $env_files ) {
			return [];
		}

		return array_values( array_filter( array_map( 'trim', explode( ',', (string) $env_files ) ) ) );
	}

	/**
	 * Loads the config spec file.
	 *
	 * @param string $path Path to the config spec file.
	 * @return void
	 */
	private function load_config_spec( $path ) {
		$config_spec = include $path;
		// A way for platforms to modify $config_spec.
		// Use with caution!
		$config_spec_filter_callback = defined( 'WP_CLI_CONFIG_SPEC_FILTER_CALLBACK' ) ? constant( 'WP_CLI_CONFIG_SPEC_FILTER_CALLBACK' ) : false;
		if ( $config_spec_filter_callback && is_callable( $config_spec_filter_callback ) ) {
			$config_spec = $config_spec_filter_callback( $config_spec );
		}
		$this->spec = $config_spec;
	}

	/**
	 * Add the given alias to the internal aliases array.
	 *
	 * @param string       $key The alias name (with or without @ prefix).
	 * @param array<mixed> $value The alias configuration.
	 * @param string       $yml_file_dir The directory of the YAML file for path resolution.
	 * @param array<mixed> $yaml The parsed YAML configuration array.
	 * @return void
	 */
	private function add_alias( $key, $value, $yml_file_dir, $yaml = [] ) {
		if ( preg_match( '#' . self::ALIAS_REGEX . '#', $key ) ) {
			// Remove the @ character from the alias name
			$key = substr( $key, 1 );
		}

		$this->aliases[ $key ]     = [];
		$this->raw_aliases[ $key ] = [];
		$is_alias                  = false;
		if ( is_array( $value ) ) {
			/** @var array<string, mixed> $val_arr */
			$val_arr = $value;
			foreach ( self::$alias_spec as $i ) {
				if ( isset( $val_arr[ $i ] ) ) {
					// Store raw value before interpolation.
					$this->raw_aliases[ $key ][ $i ] = $val_arr[ $i ];

					// Interpolate environment variables in alias values.
					$val_arr[ $i ] = self::interpolate_env_vars( $val_arr[ $i ] );
					if ( 'path' === $i ) {
						$has_alias_ssh = isset( $value['ssh'] ) && false !== $value['ssh'] && '' !== $value['ssh'];
						$has_root_ssh  = ( ! isset( $val_arr['ssh'] ) || ( false !== $value['ssh'] && '' !== $value['ssh'] ) )
							&& ( ! empty( $this->config['ssh'] ) || ! empty( $yaml['ssh'] ) );

						if ( ! $has_alias_ssh && ! $has_root_ssh && is_string( $val_arr[ $i ] ) ) {
							self::absolutize( $val_arr[ $i ], $yml_file_dir );
							$val_arr[ $i ] = Path::normalize( $val_arr[ $i ] );
						}
					}
					$this->aliases[ $key ][ $i ] = $val_arr[ $i ];
					$is_alias                    = true;
				}
			}
		}

		// If it's not an alias, it might be a group of aliases.
		if ( ! $is_alias && is_array( $value ) ) {
			/**
			 * @var array<int, string|int> $value
			 */
			$alias_group = [];
			foreach ( $value as $k ) {
				// YAML turns a bare number such as `2025` into an integer.
				$k = (string) $k;
				if ( preg_match( '#' . self::ALIAS_REGEX . '#', $k ) ) {
					// Remove the @ character from the alias name
					$alias_group[] = substr( $k, 1 );
				} elseif ( array_key_exists( $k, $this->aliases ) ) {
					// Check if the alias has been properly declared before adding it to the group
					$alias_group[] = $k;
				}
			}
			$this->aliases[ $key ]     = $alias_group;
			$this->raw_aliases[ $key ] = $alias_group;
		}
	}

	/**
	 * Get declared configuration values as an array.
	 *
	 * @return array{0: GlobalConfig, 1: array<string, mixed>}
	 */
	public function to_array() {
		/** @var GlobalConfig $config */
		$config = $this->config;
		return [ $config, $this->extra_config ];
	}

	/**
	 * Get configuration specification, i.e. list of accepted keys.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_spec() {
		return $this->spec;
	}

	/**
	 * Get any aliases defined in config files.
	 *
	 * @return array<string, mixed>
	 */
	public function get_aliases() {
		$runtime_aliases = $this->get_runtime_aliases( true );
		if ( null !== $runtime_aliases ) {
			return $runtime_aliases;
		}

		return $this->aliases;
	}

	/**
	 * Get raw aliases without environment variable interpolation.
	 *
	 * @return array<string, mixed>
	 */
	public function get_raw_aliases() {
		$runtime_aliases = $this->get_runtime_aliases( false );
		if ( null !== $runtime_aliases ) {
			return $runtime_aliases;
		}

		return $this->raw_aliases;
	}

	/**
	 * Get runtime aliases from environment variable.
	 *
	 * @param bool $interpolate Whether to interpolate environment variables.
	 * @return array<string, mixed>|null Returns aliases array if runtime alias is set, null otherwise.
	 */
	private function get_runtime_aliases( $interpolate ) {
		$runtime_alias = getenv( 'WP_CLI_RUNTIME_ALIAS' );
		if ( false === $runtime_alias ) {
			return null;
		}

		$returned_aliases = [];

		/**
		 * @var string $key
		 * @var array<string, string> $value
		 */
		foreach ( (array) json_decode( $runtime_alias, true ) as $key => $value ) {
			if ( preg_match( '#' . self::ALIAS_REGEX . '#', $key ) ) {
				$normalized_key                      = substr( $key, 1 );
				$returned_aliases[ $normalized_key ] = [];
				foreach ( self::$alias_spec as $i ) {
					if ( isset( $value[ $i ] ) ) {
						$returned_aliases[ $normalized_key ][ $i ] = $interpolate
							? self::interpolate_env_vars( $value[ $i ] )
							: $value[ $i ];
					}
				}
			}
		}

		return $returned_aliases;
	}

	/**
	 * Splits a list of arguments into positional, associative and config.
	 *
	 * @param array<string> $arguments
	 * @return array{0: array<string>, 1: array<string, mixed>, 2: array<string, mixed>}
	 */
	public function parse_args( $arguments ) {
		list( $positional_args, $mixed_args, $global_assoc, $local_assoc ) = self::extract_assoc( $arguments );
		list( $assoc_args, $runtime_config )                               = $this->unmix_assoc_args( $mixed_args, $global_assoc, $local_assoc );
		return [ $positional_args, $assoc_args, $runtime_config ];
	}

	/**
	 * Splits positional args from associative args.
	 *
	 * @param array<string> $arguments
	 * @return array{0: array<string>, 1: array<array{0: string, 1: string|bool}>, 2: array<array{0: string, 1: string|bool}>, 3: array<array{0: string, 1: string|bool}>}
	 */
	public static function extract_assoc( $arguments ) {
		$positional_args = [];
		$assoc_args      = [];
		$global_assoc    = [];
		$local_assoc     = [];
		$end_of_options  = false;

		foreach ( $arguments as $arg ) {
			$positional = null;
			$assoc_arg  = null;

			// Check for the `--` delimiter indicating end of options.
			if ( '--' === $arg ) {
				$end_of_options = true;
				continue;
			}

			// After `--`, treat all arguments as positional.
			if ( $end_of_options ) {
				$positional = $arg;
			} elseif ( preg_match( '|^--no-([^=]+)$|', $arg, $matches ) ) {
				$assoc_arg = [ $matches[1], false ];
			} elseif ( preg_match( '|^--([^=]+)$|', $arg, $matches ) ) {
				$assoc_arg = [ $matches[1], true ];
			} elseif ( preg_match( '|^--([^=]+)=(.*)|s', $arg, $matches ) ) {
				$assoc_arg = [ $matches[1], $matches[2] ];
			} elseif ( preg_match( '|^-([a-zA-Z])$|', $arg, $matches ) ) {
				// Support single-dash single-letter short arguments (e.g., -w, -v)
				// Note: Only single letters are supported to follow common CLI conventions
				// Multi-character aliases should use double-dash (e.g., --debug not -debug)
				$assoc_arg = [ $matches[1], true ];
			} elseif ( preg_match( '|^-([a-zA-Z])=(.*)|s', $arg, $matches ) ) {
				// Support single-dash single-letter short arguments with values (e.g., -n=5)
				$assoc_arg = [ $matches[1], $matches[2] ];
			} else {
				$positional = $arg;
			}

			if ( ! is_null( $assoc_arg ) ) {
				$assoc_args[] = $assoc_arg;
				if ( count( $positional_args ) ) {
					$local_assoc[] = $assoc_arg;
				} else {
					$global_assoc[] = $assoc_arg;
				}
			} elseif ( ! is_null( $positional ) ) {
				$positional_args[] = $positional;
			}
		}

		return [ $positional_args, $assoc_args, $global_assoc, $local_assoc ];
	}

	/**
	 * Separate runtime parameters from command-specific parameters.
	 *
	 * @param array<int, array{0: string, 1: mixed}> $mixed_args
	 * @param array<int, array{0: string, 1: mixed}> $global_assoc
	 * @param array<int, array{0: string, 1: mixed}> $local_assoc
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private function unmix_assoc_args( $mixed_args, $global_assoc = [], $local_assoc = [] ) {
		$assoc_args     = [];
		$runtime_config = [];

		if ( getenv( 'WP_CLI_STRICT_ARGS_MODE' ) ) {
			foreach ( $global_assoc as $tmp ) {
				[ $key, $value ] = $tmp;
				// Not a known runtime config key (e.g. `--info`, `--version`); keep it as an assoc arg
				// instead of silently dropping it, matching non-strict mode's behavior.
				if ( isset( $this->spec[ $key ] ) && false !== $this->spec[ $key ]['runtime'] ) {
					$this->assoc_arg_to_runtime_config( $key, $value, $runtime_config );
				} else {
					$this->add_assoc_arg( $assoc_args, $key, $value );
				}
			}
			foreach ( $local_assoc as $tmp ) {
				[ $key, $value ] = $tmp;
				$this->add_assoc_arg( $assoc_args, $key, $value );
			}
		} else {
			foreach ( $mixed_args as $tmp ) {
				[ $key, $value ] = $tmp;

				if ( isset( $this->spec[ $key ] ) && false !== $this->spec[ $key ]['runtime'] ) {
					$this->assoc_arg_to_runtime_config( $key, $value, $runtime_config );
				} else {
					$this->add_assoc_arg( $assoc_args, $key, $value );
				}
			}
		}

		return [ $assoc_args, $runtime_config ];
	}

	/**
	 * Add an associative argument, aggregating multiple values into an array (except for booleans).
	 *
	 * @param array<string, mixed> $assoc_args Associative arguments array passed by reference.
	 * @param string               $key        Argument key.
	 * @param mixed                $value      Argument value.
	 * @return void
	 */
	private function add_assoc_arg( &$assoc_args, $key, $value ) {
		if ( isset( $assoc_args[ $key ] ) ) {
			// Boolean flags (--flag or --no-flag) use last-wins behavior
			if ( is_bool( $value ) ) {
				$assoc_args[ $key ] = $value;
			} else {
				if ( ! is_array( $assoc_args[ $key ] ) ) {
					$assoc_args[ $key ] = [ $assoc_args[ $key ] ];
				}
				$assoc_args[ $key ][] = $value;
			}
		} else {
			$assoc_args[ $key ] = $value;
		}
	}

	/**
	 * Handle turning an $assoc_arg into a runtime arg.
	 *
	 * @param string               $key
	 * @param mixed                $value
	 * @param array<string, mixed> $runtime_config
	 * @return void
	 */
	private function assoc_arg_to_runtime_config( $key, $value, &$runtime_config ) {
		$spec_val = $this->spec[ $key ] ?? null;
		/** @var array<string, mixed> $details */
		$details = is_array( $spec_val ) ? $spec_val : [];
		if ( isset( $details['deprecated'] ) && is_string( $details['deprecated'] ) ) {
			fwrite( STDERR, "WP-CLI: The --{$key} global parameter is deprecated. {$details['deprecated']}\n" );
		}

		if ( ! empty( $details['multiple'] ) ) {
			if ( ! isset( $runtime_config[ $key ] ) || ! is_array( $runtime_config[ $key ] ) ) {
				$runtime_config[ $key ] = [];
			}
			$runtime_config[ $key ][] = $value;
		} else {
			$runtime_config[ $key ] = $value;
		}
	}

	/**
	 * Load a YAML file of parameters into scope.
	 *
	 * @param string           $path Path to YAML file.
	 * @param string|null      $current_alias Optional. Current alias name.
	 * @param array<int, string> $visited Optional. List of visited realpaths.
	 * @return void
	 */
	public function merge_yml( $path, $current_alias = null, array $visited = [] ) {
		$realpath = $path ? ( ( new SplFileInfo( $path ) )->getRealPath() ?: $path ) : false;
		if ( $realpath ) {
			if ( in_array( $realpath, $visited, true ) ) {
				return;
			}
			$visited[] = $realpath;
		}

		$yaml = self::load_yml( $path );
		if ( isset( $yaml['_'] ) && is_array( $yaml['_'] ) && ! empty( $yaml['_']['inherit'] ) && is_string( $yaml['_']['inherit'] ) ) {
			$inherit_path = Path::is_absolute( $yaml['_']['inherit'] )
				? $yaml['_']['inherit']
				: ( new SplFileInfo( Path::normalize( dirname( $path ) . '/' . $yaml['_']['inherit'] ) ) )->getRealPath();

			$this->merge_yml( $inherit_path, $current_alias, $visited );
		}
		// Prepare the base path for absolutized alias paths.
		$yml_file_dir = $path ? dirname( $path ) : '';
		foreach ( $yaml as $key => $value ) {
			if ( preg_match( '#' . self::ALIAS_REGEX . '#', $key ) ) {
				if ( is_array( $value ) ) {
					$this->add_alias( $key, $value, $yml_file_dir, $yaml );
				}
			} elseif ( 'aliases' === $key ) {
				if ( is_array( $value ) ) {
					foreach ( $value as $alias => $alias_config ) {
						// YAML turns numeric keys such as `2025` into integers.
						if ( is_array( $alias_config ) ) {
							$this->add_alias( (string) $alias, $alias_config, $yml_file_dir, $yaml );
						}
					}
				}
			} elseif ( ! isset( $this->spec[ $key ] ) || false === $this->spec[ $key ]['file'] ) {
				if ( isset( $this->extra_config[ $key ] )
					&& isset( $yaml['_'] )
					&& is_array( $yaml['_'] )
					&& ! empty( $yaml['_']['merge'] )
					&& is_array( $this->extra_config[ $key ] )
					&& is_array( $value ) ) {
					$this->extra_config[ $key ] = array_merge( $this->extra_config[ $key ], $value );
				} else {
					$this->extra_config[ $key ] = $value;
				}
			} elseif ( $this->spec[ $key ]['multiple'] ) {
				self::arrayify( $value );
				$this->config[ $key ] = array_merge( (array) $this->config[ $key ], $value );
			} else {
				if ( null !== $current_alias && '' !== $current_alias && in_array( $key, self::$alias_spec, true ) && ! in_array( $key, [ 'ssh', 'ssh-args', 'proxyjump', 'key', 'ssh_config' ], true ) ) {
					continue;
				}
				$this->config[ $key ] = $value;
			}
		}
	}

	/**
	 * Merge an array of values into the configurator config.
	 *
	 * @param array<string, mixed> $config
	 * @return void
	 */
	public function merge_array( $config ) {
		foreach ( $this->spec as $key => $details ) {
			if ( false !== $details['runtime'] && isset( $config[ $key ] ) ) {
				$value = $config[ $key ];

				if ( 'require' === $key ) {
					$value = Utils\expand_globs(
						is_array( $value ) ? array_map(
							function ( $v ) {
								return is_scalar( $v ) ? (string) $v : '';
							},
							$value
						) : ( is_scalar( $value ) ? (string) $value : '' )
					);
				}

				if ( $details['multiple'] ) {
					self::arrayify( $value );
					$this->config[ $key ] = array_merge( (array) $this->config[ $key ], $value );
				} else {
					$this->config[ $key ] = $value;
				}
			}
		}
	}

	/**
	 * Load values from a YAML file.
	 *
	 * @param string $yml_file Path to the YAML file
	 * @return array<string, mixed> Declared configuration values
	 */
	private static function load_yml( $yml_file ) {
		if ( ! $yml_file ) {
			return [];
		}

		$config = Spyc::YAMLLoad( $yml_file );

		// Make sure config-file-relative paths are made absolute.
		$yml_file_dir = dirname( $yml_file );

		if ( ! empty( $config['path'] ) && is_scalar( $config['path'] ) && ! is_bool( $config['path'] ) ) {
			$config['path'] = (string) $config['path'];
			self::absolutize( $config['path'], $yml_file_dir );
		}

		if ( isset( $config['require'] ) ) {
			self::arrayify( $config['require'] );
			// @phpstan-ignore argument.type
			$config['require'] = self::expand_globs_in_dir( array_map( 'strval', $config['require'] ), $yml_file_dir );
			foreach ( $config['require'] as &$path ) {
				self::absolutize( $path, $yml_file_dir );
			}
		}

		// Backwards compat
		// Command 'core config' was moved to 'config create'.
		if ( isset( $config['core config'] ) ) {
			$config['config create'] = $config['core config'];
			unset( $config['core config'] );
		}
		// Command 'checksum core' was moved to 'core verify-checksums'.
		if ( isset( $config['checksum core'] ) ) {
			$config['core verify-checksums'] = $config['checksum core'];
			unset( $config['checksum core'] );
		}
		// Command 'checksum plugin' was moved to 'plugin verify-checksums'.
		if ( isset( $config['checksum plugin'] ) ) {
			$config['plugin verify-checksums'] = $config['checksum plugin'];
			unset( $config['checksum plugin'] );
		}

		return $config;
	}

	/**
	 * Conform a variable to an array.
	 *
	 * @param mixed $val A string or an array
	 *
	 * @param-out array<mixed> $val
	 * @return void
	 */
	private static function arrayify( &$val ) {
		$val = (array) $val;
	}

	/**
	 * Make a path absolute.
	 *
	 * @param string $path Path to file.
	 * @param string $base Base path to prepend.
	 * @return void
	 */
	private static function absolutize( &$path, $base ) {
		if ( ! empty( $path ) ) {
			$path = Path::expand_tilde( $path );
			if ( ! Path::is_absolute( $path ) ) {
				$path = $base . DIRECTORY_SEPARATOR . $path;
			}
		}
	}

	/**
	 * Expand globs that are relative to the given directory instead of the current one.
	 *
	 * The directory is not prepended to the paths, as it can contain glob characters itself.
	 *
	 * @param array<string> $paths Paths, with or without globs.
	 * @param string        $dir   Directory the paths are relative to.
	 * @return array<string> Expanded paths, relative ones still relative to `$dir`.
	 */
	private static function expand_globs_in_dir( $paths, $dir ) {
		if ( ! preg_grep( '/[*?[\]{}!]/', $paths ) ) {
			return Utils\expand_globs( $paths );
		}

		// A relative `open_basedir` would point to the new directory, and not allow to change back.
		$relative_basedirs = array_filter(
			explode( PATH_SEPARATOR, (string) ini_get( 'open_basedir' ) ),
			static function ( $path ) {
				return '' !== $path && ! Path::is_absolute( $path );
			}
		);

		// Changing to the current directory first makes sure that it is possible to change back,
		// which can fail for the directory of another user.
		$cwd         = getcwd();
		$changed_dir = false !== $cwd
			&& ! in_array( $dir, [ '.', $cwd ], true )
			&& ! $relative_basedirs
			&& @chdir( $cwd )
			&& @chdir( $dir );

		try {
			return Utils\expand_globs( $paths );
		} finally {
			if ( $changed_dir ) {
				chdir( $cwd );
			}
		}
	}

	/**
	 * Interpolate environment variables in a string.
	 *
	 * Replaces ${env.VARIABLE_NAME} with the value of the VARIABLE_NAME environment variable.
	 *
	 * @param mixed $value The value to interpolate.
	 * @return mixed The interpolated value.
	 */
	private static function interpolate_env_vars( $value ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}

		$result = preg_replace_callback(
			'/\$\{env\.([A-Za-z0-9_]+)\}/',
			function ( $matches ) {
				$env_var = getenv( $matches[1] );
				return false !== $env_var ? $env_var : $matches[0];
			},
			$value
		);

		// Ensure we always return a string, even if preg_replace_callback fails.
		return is_string( $result ) ? $result : $value;
	}
}
