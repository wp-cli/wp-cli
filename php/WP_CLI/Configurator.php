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
	 * Raw `require` entries from merged YAML files before glob expansion,
	 * absolutized against each declaring file's directory.
	 *
	 * @var array<int, string>
	 */
	private $raw_requires = [];

	/**
	 * Raw root-level values for alias-scoped keys (`http`, `user`, `path`) from
	 * the most recently merged YAML file that declared them, even when skipped
	 * for an active `@alias`.
	 *
	 * @var array{http: mixed, user: mixed, path: mixed}
	 */
	private $raw_root_values = [
		'http' => null,
		'user' => null,
		'path' => null,
	];

	/**
	 * Regex pattern used to define an alias.
	 *
	 * @var string
	 */
	const ALIAS_REGEX = '^@[A-Za-z0-9._-]+$';

	/**
	 * Arguments that can be used in an alias.
	 *
	 * Note: Connection settings ('ssh', 'ssh-args', 'ssh-binary', 'proxyjump', 'key', 'ssh_config')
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
		'ssh-binary',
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
	 * @param bool $include_runtime Optional. Whether `WP_CLI_RUNTIME_ALIAS` overrides
	 *                              file-defined aliases. Default true.
	 * @return array<string, mixed>
	 */
	public function get_aliases( $include_runtime = true ) {
		if ( $include_runtime ) {
			$runtime_aliases = $this->get_runtime_aliases( true );
			if ( null !== $runtime_aliases ) {
				return $runtime_aliases;
			}
		}

		return $this->aliases;
	}

	/**
	 * Get raw aliases without environment variable interpolation.
	 *
	 * @param bool $include_runtime Optional. Whether `WP_CLI_RUNTIME_ALIAS` overrides
	 *                              file-defined aliases. Default true.
	 * @return array<string, mixed>
	 */
	public function get_raw_aliases( $include_runtime = true ) {
		if ( $include_runtime ) {
			$runtime_aliases = $this->get_runtime_aliases( false );
			if ( null !== $runtime_aliases ) {
				return $runtime_aliases;
			}
		}

		return $this->raw_aliases;
	}

	/**
	 * Get raw `require` entries from merged YAML files before glob expansion.
	 *
	 * @return array<int, string>
	 */
	public function get_raw_requires() {
		return $this->raw_requires;
	}

	/**
	 * Get raw root-level values for `http`, `user`, and `path` from merged YAML
	 * files, including when skipped for an active `@alias`.
	 *
	 * @return array{http: mixed, user: mixed, path: mixed}
	 */
	public function get_raw_root_values() {
		return $this->raw_root_values;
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
	 * @param string                                                           $path               Path to YAML file.
	 * @param string|null                                                      $current_alias      Optional. Current alias name.
	 * @param array<int, string>                                               $visited            Optional. List of visited realpaths.
	 * @param array<int, array{path: string, realpath: string, hash: string}>  $snapshot           Optional. Receives the opened path, resolved realpath,
	 *                                                                                             and SHA-256 of the exact bytes parsed for each loaded file,
	 *                                                                                             in load order.
	 * @param bool                                                             $allow_trust_config Optional. Whether `trust-project-config` entries in this
	 *                                                                                             file (and files it inherits) may be merged. Default true.
	 * @return array<int, string> Files that were loaded, in load order. Files pulled
	 *                            in through `_: inherit` precede the file that
	 *                            inherits from them.
	 */
	public function merge_yml( $path, $current_alias = null, array $visited = [], array &$snapshot = [], $allow_trust_config = true ) {
		$loaded_files = [];

		$realpath = $path ? ( ( new SplFileInfo( $path ) )->getRealPath() ?: $path ) : false;
		if ( $realpath ) {
			if ( in_array( $realpath, $visited, true ) ) {
				return $loaded_files;
			}
			$visited[] = $realpath;
		}

		$opened_path  = $path ? Utils\normalise_trust_path( $path ) : '';
		$content_hash = null;
		$raw_requires = [];
		$yaml         = self::load_yml( $path, false !== $realpath ? $realpath : $path, $content_hash, $raw_requires );
		if ( isset( $yaml['_'] ) && is_array( $yaml['_'] ) && ! empty( $yaml['_']['inherit'] ) && is_string( $yaml['_']['inherit'] ) ) {
			$inherit_path = Path::is_absolute( $yaml['_']['inherit'] )
				? $yaml['_']['inherit']
				: ( new SplFileInfo( Path::normalize( dirname( $path ) . '/' . $yaml['_']['inherit'] ) ) )->getRealPath();

			$loaded_files = $this->merge_yml( (string) $inherit_path, $current_alias, $visited, $snapshot, $allow_trust_config );
		}

		if ( null !== $content_hash && false !== $realpath && '' !== $opened_path ) {
			$loaded_files[] = $opened_path;
			$snapshot[]     = [
				'path'     => $opened_path,
				'realpath' => $realpath,
				'hash'     => $content_hash,
			];
		}
		if ( ! empty( $raw_requires ) ) {
			$this->raw_requires = array_merge( $this->raw_requires, $raw_requires );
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
				if ( ! $allow_trust_config && 'trust-project-config' === $key ) {
					continue;
				}
				self::arrayify( $value );
				$this->config[ $key ] = array_merge( (array) $this->config[ $key ], $value );
			} else {
				if ( 'http' === $key || 'user' === $key || 'path' === $key ) {
					$this->raw_root_values[ $key ] = $value;
				}
				if ( null !== $current_alias && '' !== $current_alias && in_array( $key, self::$alias_spec, true ) && ! in_array( $key, [ 'ssh', 'ssh-args', 'proxyjump', 'key', 'ssh_config', 'ssh-binary' ], true ) ) {
					continue;
				}
				$this->config[ $key ] = $value;
			}
		}

		return $loaded_files;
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
	 * Reads the file once and passes its contents to `Spyc::YAMLLoadString()` so
	 * the recorded SHA-256 matches the exact bytes parsed, and so a missing or
	 * newline-containing path is never parsed as inline YAML.
	 *
	 * @param string             $yml_file     Path to the YAML file (used to resolve relative paths).
	 * @param string|null        $read_path    Optional. Resolved path to read from. Defaults to `$yml_file`.
	 * @param string|null        $content_hash Optional. Receives the SHA-256 of the parsed file bytes.
	 * @param array<int, string> $raw_requires Optional. Receives absolutized `require` entries before glob expansion.
	 * @return array<string, mixed> Declared configuration values
	 */
	private static function load_yml( $yml_file, $read_path = null, &$content_hash = null, array &$raw_requires = [] ) {
		$content_hash = null;
		$raw_requires = [];

		if ( ! $yml_file ) {
			return [];
		}

		$source = null !== $read_path ? $read_path : $yml_file;
		if ( ! is_file( $source ) || ! is_readable( $source ) ) {
			return [];
		}

		$contents = @file_get_contents( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $contents ) {
			return [];
		}

		$content_hash = hash( 'sha256', $contents );
		$config       = Spyc::YAMLLoadString( $contents );

		// Make sure config-file-relative paths are made absolute.
		$yml_file_dir = dirname( $yml_file );

		if ( ! empty( $config['path'] ) && is_scalar( $config['path'] ) && ! is_bool( $config['path'] ) ) {
			$config['path'] = (string) $config['path'];
			self::absolutize( $config['path'], $yml_file_dir );
		}

		if ( isset( $config['require'] ) ) {
			self::arrayify( $config['require'] );
			// @phpstan-ignore argument.type
			$raw_require_list = array_map( 'strval', $config['require'] );
			foreach ( $raw_require_list as $raw_require ) {
				$absolutized = $raw_require;
				self::absolutize( $absolutized, $yml_file_dir );
				$raw_requires[] = $absolutized;
			}
			$config['require'] = self::expand_globs_in_dir( $raw_require_list, $yml_file_dir );
			foreach ( $config['require'] as &$path ) {
				self::absolutize( $path, $yml_file_dir );
			}
			unset( $path );
		}

		// Trusted project config paths are relative to the config file that lists
		// them, not to the current working directory: `trust-project-config: [ . ]`
		// in a global config file must mean "the directory of that file", not
		// "wherever the command happens to run".
		if ( isset( $config['trust-project-config'] ) ) {
			$raw_trust = $config['trust-project-config'];
			// A YAML list already separates entries, so keep its elements literal
			// (preserving commas in paths). A scalar string may be a comma-separated
			// list, so split it before resolving each relative path.
			if ( is_array( $raw_trust ) ) {
				$entries = $raw_trust;
			} elseif ( is_string( $raw_trust ) ) {
				$entries = Utils\split_trust_setting_list( $raw_trust );
			} else {
				$entries = [ $raw_trust ];
			}

			$config['trust-project-config'] = self::resolve_trust_config_entries( $entries, $yml_file_dir );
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
	 * Resolve relative `trust-project-config` path entries against the declaring
	 * YAML file's directory, preserving boolean values and re-indexing numerically
	 * so `array_merge()` always appends global entries after system entries.
	 *
	 * @param array<mixed> $entries      Entries from a YAML `trust-project-config` value.
	 * @param string       $yml_file_dir Directory containing the YAML file.
	 * @return array<int, mixed> Resolved, numerically indexed entries.
	 */
	private static function resolve_trust_config_entries( array $entries, $yml_file_dir ) {
		$resolved = [];
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) ) {
				$resolved = array_merge( $resolved, self::resolve_trust_config_entries( $entry, $yml_file_dir ) );
				continue;
			}
			if ( is_string( $entry ) ) {
				$entry = trim( $entry );
				if ( '' === $entry ) {
					continue;
				}
				if ( null === Utils\parse_trust_setting_bool( $entry ) ) {
					self::absolutize( $entry, $yml_file_dir );
				}
			}
			$resolved[] = $entry;
		}

		return $resolved;
	}

	/**
	 * Resolve relative runtime `trust-project-config` entries against the startup
	 * working directory so child processes launched after `chdir()` keep the
	 * original trust scope.
	 *
	 * Preserves booleans (including string spellings) and array / quoted
	 * comma-separated-list semantics. Resolved entries that contain commas,
	 * double quotes, or leading/trailing whitespace are double-quoted so they
	 * round-trip through `Utils\split_trust_setting_list()` in this process and
	 * in child processes.
	 *
	 * @param mixed        $value    Raw runtime `trust-project-config` value.
	 * @param string|false $base_dir Startup working directory, or false if unavailable.
	 * @return array<int, mixed> Resolved, numerically indexed entries.
	 */
	public static function resolve_runtime_trust_config( $value, $base_dir ) {
		$has_base = is_string( $base_dir ) && '' !== $base_dir;
		$base     = $has_base ? rtrim( $base_dir, '/\\' ) : '';
		$resolved = [];

		foreach ( (array) $value as $item ) {
			if ( is_array( $item ) ) {
				$resolved = array_merge( $resolved, self::resolve_runtime_trust_config( $item, $base_dir ) );
				continue;
			}

			if ( ! is_string( $item ) ) {
				$resolved[] = $item;
				continue;
			}

			foreach ( Utils\split_trust_setting_list( $item ) as $entry ) {
				if ( null === Utils\parse_trust_setting_bool( $entry ) ) {
					$entry = Path::expand_tilde( $entry );
					if ( ! Path::is_absolute( $entry ) ) {
						if ( ! $has_base ) {
							// Fail closed when the startup directory cannot be determined.
							continue;
						}
						$entry = $base . DIRECTORY_SEPARATOR . $entry;
					}
					$entry = Utils\normalise_trust_path( $entry );
					if ( '' === $entry ) {
						continue;
					}
				}

				if ( false !== strpos( $entry, ',' ) || false !== strpos( $entry, '"' ) || trim( $entry ) !== $entry ) {
					$entry = '"' . str_replace( '"', '""', $entry ) . '"';
				}

				$resolved[] = $entry;
			}
		}

		return $resolved;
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
