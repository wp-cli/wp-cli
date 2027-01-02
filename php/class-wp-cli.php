<?php

use cli\Colors;
use Mustangostang\Spyc;
use WP_CLI\Configurator;
use WP_CLI\Dispatcher;
use WP_CLI\Dispatcher\CommandAddition;
use WP_CLI\Dispatcher\CommandFactory;
use WP_CLI\Dispatcher\DisabledCommand;
use WP_CLI\Dispatcher\LazyCommand;
use WP_CLI\Dispatcher\CommandNamespace;
use WP_CLI\Dispatcher\CompositeCommand;
use WP_CLI\Dispatcher\RootCommand;
use WP_CLI\DocParser;
use WP_CLI\ExitException;
use WP_CLI\FileCache;
use WP_CLI\Loggers\Execution;
use WP_CLI\Path;
use WP_CLI\Process;
use WP_CLI\ProcessRun;
use WP_CLI\Runner;
use WP_CLI\SynopsisParser;
use WP_CLI\Utils;
use WP_CLI\WpHttpCacheManager;

/**
 * Various utilities for WP-CLI commands.
 *
 * @phpstan-type GlobalConfig array{path: string|null, ssh: string|null, 'ssh-args': string[], http: string|null, url: string|null, user: string|null, 'skip-plugins': true|string[], 'skip-themes': true|string[], 'skip-packages': bool, require: string[], exec: string[], 'trust-project-config': array<int, mixed>, context: string, debug: string|bool, prompt: string|bool, quiet: bool, apache_modules: string[], 'assume-https': bool, color: string|bool, disabled_commands: string[], locale: string, 'allow-root': bool, alias: string}
 *
 * @phpstan-type FlagParameter array{type: 'flag', name: string, description?: string, optional?: bool, repeating?: bool, aliases?: string[]}
 * @phpstan-type AssocParameter array{type: 'assoc', name: string, description?: string, options?: string[], default?: string, optional?: bool, value: array{optional: bool, name?: string}, repeating?: bool, aliases?: string[]}
 * @phpstan-type PositionalParameter array{type: 'positional', name: string, description?: string, optional?: bool, repeating?: bool}
 * @phpstan-type GenericParameter array{type: 'generic', optional?: bool, repeating?: bool}
 * @phpstan-type UnknownParameter array{type:'unknown', optional?: bool, repeating?: bool}
 * @phpstan-type CommandSynopsis FlagParameter|AssocParameter|PositionalParameter|GenericParameter|UnknownParameter
 */
class WP_CLI {

	/**
	 * @var \WP_CLI\Loggers\Base
	 */
	private static $logger;

	/**
	 * @var array<string, array<int, callable>>
	 */
	private static $hooks = [];

	/**
	 * Bundled registration state captured when each hook callback was added, keyed like `$hooks`.
	 *
	 * @var array<string, array<int, bool>>
	 */
	private static $hook_bundled = [];

	/**
	 * @var array<string, array<int|string, mixed>>
	 */
	private static $hooks_passed = [];

	/**
	 * Hooks with arguments that work like actions rather than filters.
	 *
	 * Every callback receives the original arguments: return values are ignored, and changes
	 * made through by-reference parameters don't reach the next callback. Add any new hook
	 * that passes arguments without using the callbacks' return values here.
	 *
	 * @var array<string, true>
	 */
	private static $action_hooks = [ 'find_command_to_run_pre' => true ];

	/**
	 * @var bool
	 */
	private static $capture_exit = false;

	/**
	 * Whether WP-CLI itself is deliberately exiting, e.g. via WP_CLI::error().
	 *
	 * @var bool
	 */
	private static $is_halting = false;

	/**
	 * @var array<int|string, mixed>
	 */
	private static $deferred_additions = [];

	/**
	 * Composer autoloaders that located the classes of deferred lazy commands, keyed by command name.
	 *
	 * @var array<string, \Composer\Autoload\ClassLoader|null>
	 */
	private static $deferred_class_loaders = [];

	/**
	 * Whether commands currently being registered via `WP_CLI::add_command()` are bundled with WP-CLI.
	 *
	 * @var bool
	 */
	private static $registering_bundled = false;

	/**
	 * Bundled state for deferred command additions, keyed by command name.
	 *
	 * @var array<string, bool>
	 */
	private static $deferred_bundled = [];

	/**
	 * Placeholder parent command paths created for deferred subcommands, keyed by normalized path.
	 *
	 * @var array<string, true>
	 */
	private static $placeholder_parents = [];

	/**
	 * Deferred command names currently being reattached after a placeholder parent was replaced,
	 * keyed by command name with active nesting depth.
	 *
	 * @var array<string, int>
	 */
	private static $reattaching_deferred = [];

	/**
	 * Cached list of global argument names.
	 *
	 * @var array<string>|null
	 */
	private static $global_arg_names;

	/**
	 * Set the logger instance.
	 *
	 * @param \WP_CLI\Loggers\Base $logger Logger instance to set.
	 * @return void
	 */
	public static function set_logger( $logger ) {
		self::$logger = $logger;
	}

	/**
	 * Get the logger instance.
	 *
	 * @return \WP_CLI\Loggers\Base Logger instance.
	 */
	public static function get_logger() {
		return self::$logger;
	}

	/**
	 * Get the Configurator instance
	 *
	 * @return Configurator
	 */
	public static function get_configurator() {
		static $configurator;

		if ( ! $configurator ) {
			$configurator = new Configurator( WP_CLI_ROOT . '/php/config-spec.php' );
		}

		return $configurator;
	}

	/**
	 * @return RootCommand
	 */
	public static function get_root_command() {
		static $root;

		if ( ! $root ) {
			$root = new RootCommand();
		}

		return $root;
	}

	/**
	 * @return Runner
	 */
	public static function get_runner() {
		static $runner;

		if ( ! $runner ) {
			$runner = new Runner();
		}

		return $runner;
	}

	/**
	 * @return FileCache
	 */
	public static function get_cache() {
		static $cache;

		if ( ! $cache ) {
			$dir      = Utils\get_cache_dir();
			$ttl      = Utils\get_env_or_config( 'WP_CLI_CACHE_EXPIRY' );
			$max_size = Utils\get_env_or_config( 'WP_CLI_CACHE_MAX_SIZE' );
			// 6 months, 300mb. A value of 0 turns that limit off.
			$cache = new FileCache(
				$dir,
				( (int) $ttl || is_numeric( $ttl ) ) ? (int) $ttl : 15552000,
				( (int) $max_size || is_numeric( $max_size ) ) ? (int) $max_size : 314572800
			);

			// Clean older files on shutdown with 1/50 probability.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- no crypto and WP not loaded.
			if ( 0 === mt_rand( 0, 50 ) ) {
				register_shutdown_function(
					function () use ( $cache ) {
						$cache->clean();
					}
				);
			}
		}

		return $cache;
	}

	/**
	 * Set the database/site URL for WordPress.
	 *
	 * @param string $url
	 * @return void
	 */
	public static function set_url( $url ) {
		self::debug( 'Set URL: ' . $url, 'bootstrap' );
		$url_parts = Utils\parse_url( $url );
		if ( is_array( $url_parts ) ) {
			self::set_url_params( $url_parts );
		}
	}

	/**
	 * @param array<string, int|string> $url_parts
	 * @return void
	 */
	private static function set_url_params( $url_parts ) {
		$f = function ( $key ) use ( $url_parts ) {
			return Utils\get_flag_value( $url_parts, $key, '' );
		};

		if ( isset( $url_parts['host'] ) ) {
			if ( isset( $url_parts['scheme'] ) && 'https' === strtolower( (string) $url_parts['scheme'] ) ) {
				$_SERVER['HTTPS'] = 'on';
			} elseif ( ! self::get_config( 'assume-https' ) ) {
				unset( $_SERVER['HTTPS'] );
			}

			$_SERVER['HTTP_HOST'] = (string) $url_parts['host'];
			if ( isset( $url_parts['port'] ) ) {
				$_SERVER['HTTP_HOST'] .= ':' . (string) $url_parts['port'];
			}

			$_SERVER['SERVER_NAME'] = (string) $url_parts['host'];
		}

		$_SERVER['REQUEST_URI']  = $f( 'path' ) . ( isset( $url_parts['query'] ) ? '?' . (string) $url_parts['query'] : '' );
		$_SERVER['SERVER_PORT']  = Utils\get_flag_value( $url_parts, 'port', '80' );
		$_SERVER['QUERY_STRING'] = $f( 'query' );
	}

	/**
	 * @return WpHttpCacheManager
	 */
	public static function get_http_cache_manager() {
		static $http_cacher;

		if ( ! $http_cacher ) {
			$http_cacher = new WpHttpCacheManager( self::get_cache() );
		}

		return $http_cacher;
	}

	/**
	 * Colorize a string for output.
	 *
	 * Yes, you can change the color of command line text too. For instance,
	 * here's how `WP_CLI::success()` colorizes "Success: "
	 *
	 * ```
	 * WP_CLI::colorize( "%GSuccess:%n " )
	 * ```
	 *
	 * Uses `\cli\Colors::colorize()` to transform color tokens to display
	 * settings. Choose from the following tokens (and note 'reset'):
	 *
	 * * %y => ['color' => 'yellow'],
	 * * %g => ['color' => 'green'],
	 * * %b => ['color' => 'blue'],
	 * * %r => ['color' => 'red'],
	 * * %p => ['color' => 'magenta'],
	 * * %m => ['color' => 'magenta'],
	 * * %c => ['color' => 'cyan'],
	 * * %w => ['color' => 'grey'],
	 * * %k => ['color' => 'black'],
	 * * %n => ['color' => 'reset'],
	 * * %Y => ['color' => 'yellow', 'style' => 'bright'],
	 * * %G => ['color' => 'green', 'style' => 'bright'],
	 * * %B => ['color' => 'blue', 'style' => 'bright'],
	 * * %R => ['color' => 'red', 'style' => 'bright'],
	 * * %P => ['color' => 'magenta', 'style' => 'bright'],
	 * * %M => ['color' => 'magenta', 'style' => 'bright'],
	 * * %C => ['color' => 'cyan', 'style' => 'bright'],
	 * * %W => ['color' => 'grey', 'style' => 'bright'],
	 * * %K => ['color' => 'black', 'style' => 'bright'],
	 * * %N => ['color' => 'reset', 'style' => 'bright'],
	 * * %3 => ['background' => 'yellow'],
	 * * %2 => ['background' => 'green'],
	 * * %4 => ['background' => 'blue'],
	 * * %1 => ['background' => 'red'],
	 * * %5 => ['background' => 'magenta'],
	 * * %6 => ['background' => 'cyan'],
	 * * %7 => ['background' => 'grey'],
	 * * %0 => ['background' => 'black'],
	 * * %F => ['style' => 'blink'],
	 * * %U => ['style' => 'underline'],
	 * * %8 => ['style' => 'inverse'],
	 * * %9 => ['style' => 'bright'],
	 * * %_ => ['style' => 'bright']
	 *
	 * @access public
	 * @category Output
	 *
	 * @param string $string String to colorize for output, with color tokens.
	 * @return string Colorized string.
	 */
	public static function colorize( $string ) {
		return Colors::colorize( $string, self::get_runner()->in_color() );
	}

	/**
	 * Schedule a callback to be executed at a certain point.
	 *
	 * Hooks conceptually are very similar to WordPress actions. WP-CLI hooks
	 * are typically called before WordPress is loaded.
	 *
	 * WP-CLI hooks include:
	 *
	 * * `before_add_command:<command>` (1) - Before the command is added.
	 * * `after_add_command:<command>` - After the command was added.
	 * * `before_invoke:<command>` (1) - Just before a command is invoked.
	 * * `after_invoke:<command>` (1) - Just after a command is invoked.
	 * * `find_command_to_run_pre` (1) - Just before WP-CLI finds the command to run.
	 * * `unregistered_command_hint` (2) - Filters the hint shown for a command
	 *   that is not registered.
	 * * `before_registering_contexts` (1) - Before the contexts are registered.
	 * * `before_wp_load` - Just before the WP load process begins.
	 * * `before_wp_config_load` - After wp-config.php has been located.
	 * * `after_wp_config_load` - After wp-config.php has been loaded into scope.
	 * * `after_wp_load` - Just after the WP load process has completed.
	 * * `before_run_command` (3) - Just before the command is executed.
	 * * `before_ssh` - Before executing a command through any supported remote mode.
	 *
	 * The parentheses behind the hook name denote the number of arguments
	 * being passed into the hook. For such hooks, the callback should return
	 * the first argument again, making them work like a WP filter. The exception
	 * is `find_command_to_run_pre`, which works like a WP action: every callback
	 * receives the same arguments, and return values are ignored.
	 *
	 * WP-CLI commands can create their own hooks with `WP_CLI::do_hook()`.
	 *
	 * If additional arguments are passed through the `WP_CLI::do_hook()` call,
	 * these will be passed on to the callback provided by `WP_CLI::add_hook()`.
	 *
	 * ```
	 * # `wp network meta` confirms command is executing in multisite context.
	 * WP_CLI::add_command( 'network meta', 'Network_Meta_Command', array(
	 *    'before_invoke' => function ( $name ) {
	 *        if ( !is_multisite() ) {
	 *            WP_CLI::error( 'This is not a multisite installation.' );
	 *        }
	 *    }
	 * ) );
	 * ```
	 *
	 * @access public
	 * @category Registration
	 *
	 * @param string   $when     Identifier for the hook.
	 * @param callable $callback Callback to execute when hook is called.
	 * @return void
	 */
	public static function add_hook( $when, $callback ) {
		$hook_bundled = self::$registering_bundled || self::is_early_bundled_caller();

		if ( array_key_exists( $when, self::$hooks_passed ) ) {
			self::debug(
				sprintf(
					'Immediately invoking on passed hook "%s": %s',
					$when,
					Utils\describe_callable( $callback )
				),
				'hooks'
			);
			$previous_bundled          = self::$registering_bundled;
			self::$registering_bundled = $hook_bundled;
			try {
				call_user_func_array( $callback, (array) self::$hooks_passed[ $when ] );
			} finally {
				self::$registering_bundled = $previous_bundled;
			}
		}

		$index                                 = isset( self::$hooks[ $when ] ) ? count( self::$hooks[ $when ] ) : 0;
		self::$hooks[ $when ][ $index ]        = $callback;
		self::$hook_bundled[ $when ][ $index ] = $hook_bundled;
	}

	/**
	 * Execute callbacks registered to a given hook.
	 *
	 * See `WP_CLI::add_hook()` for details on WP-CLI's internal hook system.
	 * Commands can provide and call their own hooks.
	 *
	 * @access public
	 * @category Registration
	 *
	 * @param string $when    Identifier for the hook.
	 * @param mixed  ...$args Optional. Arguments that will be passed onto the
	 *                        callback provided by `WP_CLI::add_hook()`.
	 * @return null|mixed Returns the first optional argument if optional
	 *                    arguments were passed, otherwise returns null.
	 */
	public static function do_hook( $when, ...$args ) {
		self::$hooks_passed[ $when ] = $args;

		$has_args = count( $args ) > 0;

		if ( ! isset( self::$hooks[ $when ] ) ) {
			if ( $has_args ) {
				return $args[0];
			}

			return null;
		}

		self::debug(
			sprintf(
				'Processing hook "%s" with %d callbacks',
				$when,
				count( self::$hooks[ $when ] )
			),
			'hooks'
		);

		foreach ( self::$hooks[ $when ] as $index => $callback ) {
			self::debug(
				sprintf(
					'On hook "%s": %s',
					$when,
					Utils\describe_callable( $callback )
				),
				'hooks'
			);

			$previous_bundled          = self::$registering_bundled;
			self::$registering_bundled = ! empty( self::$hook_bundled[ $when ][ $index ] );

			try {
				if ( $has_args && isset( self::$action_hooks[ $when ] ) ) {
					// A copy for each callback, so by-reference parameters can't change the next one's arguments.
					$callback_args = $args;
					$callback( ...$callback_args );
				} elseif ( $has_args ) {
					$return_value = $callback( ...$args );
					if ( isset( $return_value ) ) {
						$args[0] = $return_value;
					}
				} else {
					$callback();
				}
			} finally {
				self::$registering_bundled = $previous_bundled;
			}
		}

		if ( $has_args ) {
			return $args[0];
		}

		return null;
	}

	/**
	 * Add a callback to a WordPress action or filter.
	 *
	 * `add_action()` without needing access to `add_action()`. If WordPress is
	 * already loaded though, you should use `add_action()` (and `add_filter()`)
	 * instead.
	 *
	 * @access public
	 * @category Registration
	 *
	 * @param string   $tag             Named WordPress action or filter.
	 * @param callable $function_to_add Callable to execute when the action or filter is evaluated.
	 * @param integer  $priority        Priority to add the callback as.
	 * @param integer  $accepted_args   Number of arguments to pass to callback.
	 * @return true
	 */
	public static function add_wp_hook( $tag, $function_to_add, $priority = 10, $accepted_args = 1 ) {
		global $wp_filter, $merged_filters;

		if ( function_exists( 'add_filter' ) ) {
			add_filter( $tag, $function_to_add, $priority, $accepted_args );
		} else {
			$idx = self::wp_hook_build_unique_id( $function_to_add );

			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This is intentional & the purpose of this function.
			$wp_filter[ $tag ][ $priority ][ $idx ] = [
				'function'      => $function_to_add,
				'accepted_args' => $accepted_args,
			];
			unset( $merged_filters[ $tag ] );
		}

		return true;
	}

	/**
	 * Build Unique ID for storage and retrieval.
	 *
	 * Essentially _wp_filter_build_unique_id() without needing access to _wp_filter_build_unique_id()
	 *
	 * @param callable $function
	 * @return string|false
	 */
	private static function wp_hook_build_unique_id( $function ) {
		if ( is_string( $function ) ) {
			return $function;
		}

		if ( is_object( $function ) ) {
			// Closures are currently implemented as objects.
			return (string) spl_object_id( $function );
		}

		$function = (array) $function;

		if ( ! isset( $function[1] ) || ! is_string( $function[1] ) ) {
			return false;
		}

		if ( is_object( $function[0] ) ) {
			// Object Class Calling.
			return ( (string) spl_object_id( $function[0] ) ) . $function[1];
		}

		if ( is_string( $function[0] ) ) {
			// Static Calling.
			return $function[0] . '::' . $function[1];
		}

		return false;
	}

	/**
	 * Find out whether a class can be loaded, and which Composer autoloader would load it, without loading it.
	 *
	 * @param string $class_name Class name.
	 * @return bool|\Composer\Autoload\ClassLoader The Composer autoloader that would load the class, true if
	 *                                                the class is loaded already or another autoloader comes
	 *                                                before that one, or false if no Composer autoloader can.
	 */
	private static function find_class_loader( $class_name ) {
		if ( class_exists( $class_name, false ) ) {
			return true;
		}

		$normalized_class       = ltrim( $class_name, '\\' );
		$after_other_autoloader = false;
		foreach ( spl_autoload_functions() ?: [] as $autoloader ) {
			if ( is_array( $autoloader ) && $autoloader[0] instanceof \WP_CLI\Autoloader ) {
				if ( false !== $autoloader[0]->find_file( $normalized_class ) ) {
					return true;
				}
				continue;
			}

			if ( ! is_array( $autoloader ) || ! $autoloader[0] instanceof \Composer\Autoload\ClassLoader ) {
				// There is no telling whether this one would load the class first.
				$after_other_autoloader = true;
				continue;
			}

			if ( $autoloader[0]->findFile( $normalized_class ) ) {
				return $after_other_autoloader ? true : $autoloader[0];
			}
		}

		return false;
	}

	/**
	 * Set whether subsequent `WP_CLI::add_command()` calls are registering bundled commands.
	 *
	 * @param bool $is_bundled Whether commands being registered are bundled with WP-CLI.
	 * @return void
	 */
	public static function set_registering_bundled( $is_bundled ) {
		self::$registering_bundled = (bool) $is_bundled;
	}

	/**
	 * Check whether `WP_CLI::add_command()` is currently registering bundled commands.
	 *
	 * @return bool
	 */
	public static function is_registering_bundled() {
		return self::$registering_bundled;
	}

	/**
	 * Check whether the immediate caller of `WP_CLI::add_command()` or `WP_CLI::add_hook()`
	 * is a bundled Composer `autoload.files` entry or Phar vendor file loaded before
	 * `IncludeFallbackAutoloader` ran.
	 *
	 * @return bool
	 */
	private static function is_early_bundled_caller() {
		if (
			self::$registering_bundled
			|| empty( $GLOBALS['__composer_autoload_files'] )
			|| ! is_callable( [ \WP_CLI\Bootstrap\IncludeFallbackAutoloader::class, 'has_loaded' ] )
			|| \WP_CLI\Bootstrap\IncludeFallbackAutoloader::has_loaded()
			|| ! is_callable( [ \WP_CLI\Bootstrap\IncludeFallbackAutoloader::class, 'is_early_bundled_autoload_caller' ] )
		) {
			return false;
		}

		// Frame 0 is this helper; frame 1 is the direct caller of add_command() or add_hook().
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Two-frame caller check only when vendor/autoload.php was loaded before IncludeFallbackAutoloader.
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 2 );

		return isset( $trace[1]['file'] )
			&& \WP_CLI\Bootstrap\IncludeFallbackAutoloader::is_early_bundled_autoload_caller( $trace[1]['file'] );
	}

	/**
	 * Register a command to WP-CLI.
	 *
	 * WP-CLI supports using any callable class, function, or closure as a
	 * command. `WP_CLI::add_command()` is used for both internal and
	 * third-party command registration.
	 *
	 * Command arguments are parsed from PHPDoc by default, but also can be
	 * supplied as an optional third argument during registration.
	 *
	 * ```
	 * # Register a custom 'foo' command to output a supplied positional param.
	 * #
	 * # $ wp foo bar --append=qux
	 * # Success: bar qux
	 *
	 * /**
	 *  * My awesome closure command
	 *  *
	 *  * <message>
	 *  * : An awesome message to display
	 *  *
	 *  * --append=<message>
	 *  * : An awesome message to append to the original message.
	 *  *
	 *  * @when before_wp_load
	 *  *\/
	 * $foo = function( $args, $assoc_args ) {
	 *     WP_CLI::success( $args[0] . ' ' . $assoc_args['append'] );
	 * };
	 * WP_CLI::add_command( 'foo', $foo );
	 * ```
	 *
	 * @access public
	 * @category Registration
	 *
	 * @param string                          $name     Name for the command (e.g. "post list" or "site empty").
	 * @param callable|object|string|string[] $callable Command implementation as a class, function or closure.
	 * @param array                           $args {
	 *    Optional. An associative array with additional registration parameters.
	 *
	 *    @type callable $before_invoke Callback to execute before invoking the command.
	 *    @type callable $after_invoke  Callback to execute after invoking the command.
	 *    @type string   $shortdesc     Short description (80 char or less) for the command.
	 *    @type string   $longdesc      Description of arbitrary length for examples, etc.
	 *    @type string   $synopsis      The synopsis for the command (string or array).
	 *    @type string   $when          Execute callback on a named WP-CLI hook (e.g. before_wp_load).
	 *    @type bool     $is_deferred   Whether the command addition had already been deferred.
	 * }
	 * @return bool True on success, false if deferred, hard error if registration failed.
	 *
	 * @phpstan-param array<string, mixed> $args
	 */
	public static function add_command( $name, $callable, $args = [] ) {
		// Bail immediately if the WP-CLI executable has not been run.
		if ( ! defined( 'WP_CLI' ) ) {
			return false;
		}

		// Commands registered by class name are only loaded once they are actually needed,
		// unless arguments are passed that require inspecting the command right away.
		$class_loader = is_string( $callable )
			&& false === strpos( $callable, '::' )
			&& ! function_exists( $callable )
			? self::find_class_loader( $callable )
			: false;
		$is_lazy      = is_string( $callable )
			&& false !== $class_loader
			&& ! array_intersect( [ 'shortdesc', 'longdesc', 'synopsis', 'when' ], array_keys( $args ) )
			&& ! getenv( 'WP_CLI_DISABLE_LAZY_COMMANDS' );

		// Autoloaders registered later, such as the one of the Phar when a project
		// requires its own copy of a bundled command, may provide a different
		// definition of the same class. Remember which one an eager registration
		// would have loaded.
		$class_loader = $class_loader instanceof \Composer\Autoload\ClassLoader ? $class_loader : null;

		if ( ! empty( $args['is_deferred'] ) && array_key_exists( $name, self::$deferred_class_loaders ) ) {
			if ( $is_lazy ) {
				$class_loader = self::$deferred_class_loaders[ $name ];
			}
			unset( self::$deferred_class_loaders[ $name ] );
		}

		$is_bundled = self::$registering_bundled;
		if ( ! empty( $args['is_deferred'] ) && array_key_exists( $name, self::$deferred_bundled ) ) {
			$is_bundled = self::$deferred_bundled[ $name ];
			if ( ! array_key_exists( $name, self::$deferred_additions ) ) {
				unset( self::$deferred_bundled[ $name ] );
			}
		} elseif ( empty( $args['is_deferred'] ) ) {
			unset( self::$deferred_bundled[ $name ] );
			if ( ! $is_bundled && self::is_early_bundled_caller() ) {
				$is_bundled = true;
			}
		}

		$valid = false;
		if ( $is_lazy ) {
			// Validated once the command is materialized.
			$valid = true;
		} elseif ( is_callable( $callable ) ) {
			$valid = true;
		} elseif ( is_string( $callable ) && class_exists( $callable ) ) {
			$valid = true;
		} elseif ( is_object( $callable ) ) {
			$valid = true;
		} elseif ( is_array( $callable ) && Utils\is_valid_class_and_method_pair( $callable ) ) {
			$valid = true;
		}
		if ( ! $valid ) {
			if ( is_array( $callable ) ) {
				$callable[0] = is_object( $callable[0] ) ? get_class( $callable[0] ) : $callable[0];
				$callable    = [ $callable[0], $callable[1] ];
			}
			self::error( sprintf( 'Callable %s does not exist, and cannot be registered as `wp %s`.', (string) json_encode( $callable ), $name ) );
		}

		$addition = new CommandAddition();

		/**
		 * Action triggered before a command is added to WP-CLI.
		 *
		 * @param CommandAddition $addition Details about the command addition, including ability to abort.
		 */
		self::do_hook( "before_add_command:{$name}", $addition );

		if ( $addition->was_aborted() ) {
			self::warning( "Aborting the addition of the command '{$name}' with reason: {$addition->get_reason()}." );
		}

		$path = preg_split( '/\s+/', $name ) ?: [];

		$leaf_name = (string) array_pop( $path );

		$command             = self::get_root_command();
		$traversed           = [];
		$placeholder_parents = [];

		while ( ! empty( $path ) ) {
			$subcommand_name = $path[0];
			$parent          = implode( ' ', $path );
			$traversed[]     = $subcommand_name;
			$traversed_path  = implode( ' ', $traversed );
			$subcommand      = $command->get_registered_subcommand( $subcommand_name );
			if ( $subcommand ) {
				array_shift( $path );
			} else {
				$subcommand = $command->find_subcommand( $path );
			}

			// Parent not found. Defer addition or create an empty container as
			// needed.
			if ( ! $subcommand ) {
				if ( isset( $args['is_deferred'] ) && $args['is_deferred'] ) {
					$subcommand = new CompositeCommand(
						$command,
						$subcommand_name,
						new DocParser( '' )
					);
					if ( $is_bundled ) {
						$subcommand->set_bundled( true );
					}

					self::debug(
						"Adding empty container for deferred command: {$name}",
						'commands'
					);

					$command->add_subcommand( $subcommand_name, $subcommand );
					self::$placeholder_parents[ $traversed_path ] = true;
					$placeholder_parents[]                        = $traversed_path;
				} else {
					self::debug( "Deferring command: {$name}", 'commands' );

					if ( $is_lazy ) {
						self::$deferred_class_loaders[ $name ] = $class_loader;
					}

					self::$deferred_bundled[ $name ] = $is_bundled;

					/**
					 * @var callable $callable
					 */

					self::defer_command_addition(
						$name,
						$parent,
						$callable,
						$args
					);

					return false;
				}
			} elseif ( ! empty( $args['is_deferred'] ) && isset( self::$placeholder_parents[ $traversed_path ] ) ) {
				$placeholder_parents[] = $traversed_path;
			}

			$command = $subcommand;
		}

		$previous_bundled          = self::$registering_bundled;
		self::$registering_bundled = $is_bundled;
		try {
			foreach ( [ 'before_invoke', 'after_invoke' ] as $when ) {
				if ( isset( $args[ $when ] ) && is_callable( $args[ $when ] ) ) {
					self::add_hook( "{$when}:{$name}", $args[ $when ] );
				}
			}

			if ( empty( self::$reattaching_deferred[ $name ] ) && ! empty( $placeholder_parents ) ) {
				$reattach_args = $args;
				unset( $reattach_args['before_invoke'], $reattach_args['after_invoke'] );
				foreach ( $placeholder_parents as $placeholder_parent ) {
					$reattach_state       = new \stdClass();
					$reattach_state->done = false;
					self::add_hook(
						"after_add_command:{$placeholder_parent}",
						static function () use ( $name, $callable, $reattach_args, $reattach_state ) {
							if ( $reattach_state->done ) {
								return;
							}
							$reattach_state->done                = true;
							self::$reattaching_deferred[ $name ] = ( self::$reattaching_deferred[ $name ] ?? 0 ) + 1;
							try {
								WP_CLI::add_command( $name, $callable, $reattach_args );
							} finally {
								--self::$reattaching_deferred[ $name ];
								if ( 0 === self::$reattaching_deferred[ $name ] ) {
									unset( self::$reattaching_deferred[ $name ] );
								}
							}
						}
					);
				}
			}
		} finally {
			self::$registering_bundled = $previous_bundled;
		}

		$full_name        = empty( $traversed ) ? $leaf_name : implode( ' ', $traversed ) . ' ' . $leaf_name;
		$existing_command = $command->get_registered_subcommand( $leaf_name );

		if ( $is_lazy && ! $addition->was_aborted() && ( ! $existing_command || $existing_command instanceof LazyCommand ) ) {
			/** @var class-string $callable */
			if ( $existing_command instanceof LazyCommand ) {
				$existing_command->add_class( $callable, $class_loader, $is_bundled );
			} else {
				$command->add_subcommand( $leaf_name, new LazyCommand( $command, $leaf_name, $callable, $class_loader, $is_bundled ) );
			}

			unset( self::$placeholder_parents[ $full_name ] );

			self::debug( "Registering lazy command: {$name}", 'commands' );

			/**
			 * Action triggered after a command has been added to WP-CLI.
			 */
			self::do_hook( "after_add_command:{$name}" );
			return true;
		}

		if ( $is_lazy && ! class_exists( $callable ) ) {
			self::error( sprintf( 'Callable %s does not exist, and cannot be registered as `wp %s`.', (string) json_encode( $callable ), $name ) );
		}

		$leaf_command = CommandFactory::create( $leaf_name, $callable, $command, $is_bundled );

		if ( $addition->was_aborted() ) {
			$leaf_command = new DisabledCommand( $command, $leaf_name, $leaf_command->get_docparser(), $addition->get_reason() );
			if ( $is_bundled ) {
				$leaf_command->set_bundled( true );
			}
		}

		// Only add a command namespace if the command itself does not exist yet.
		if ( $leaf_command instanceof CommandNamespace
			&& false !== $command->get_registered_subcommand( $leaf_name ) ) {
			return false;
		}

		// Reattach commands attached to namespace to real command.
		$subcommand_name  = (array) $leaf_name;
		$existing_command = $command->get_registered_subcommand( $leaf_name );
		if ( $existing_command instanceof LazyCommand ) {
			$existing_command = $command->find_subcommand( $subcommand_name );
		}
		if ( $existing_command instanceof CompositeCommand && $existing_command->can_have_subcommands() ) {
			if ( $leaf_command instanceof CommandNamespace || ! $leaf_command->can_have_subcommands() ) {
				$command_to_keep = $existing_command;
			} else {
				$command_to_keep = $leaf_command;
			}

			self::merge_sub_commands( $command_to_keep, $existing_command, $leaf_command );
		}

		/** @var Dispatcher\Subcommand|Dispatcher\CompositeCommand|Dispatcher\CommandNamespace $leaf_command */

		if ( ! $command->can_have_subcommands() ) {
			throw new Exception(
				sprintf(
					"'%s' can't have subcommands.",
					implode( ' ', Dispatcher\get_path( $command ) )
				)
			);
		}

		/** @var Dispatcher\Subcommand $leaf_command */

		if ( isset( $args['shortdesc'] ) && is_string( $args['shortdesc'] ) ) {
			$leaf_command->set_shortdesc( $args['shortdesc'] );
		}

		if ( isset( $args['longdesc'] ) && is_string( $args['longdesc'] ) ) {
			$leaf_command->set_longdesc( $args['longdesc'] );
		}

		if ( isset( $args['synopsis'] ) ) {
			if ( is_string( $args['synopsis'] ) ) {
				$leaf_command->set_synopsis( $args['synopsis'] );
			} elseif ( is_array( $args['synopsis'] ) ) {
				/** @var array<int, array<string, mixed>> $synopsis_array */
				$synopsis_array = $args['synopsis'];
				$synopsis       = SynopsisParser::render( $synopsis_array );
				$leaf_command->set_synopsis( $synopsis );
				$long_desc = '';
				$bits      = explode( ' ', $synopsis );
				foreach ( $synopsis_array as $key => $arg ) {
					$long_desc .= $bits[ $key ] . "\n";
					if ( ! empty( $arg['description'] ) && is_string( $arg['description'] ) ) {
						$long_desc .= ': ' . $arg['description'] . "\n";
					}
					$yamlify = [];
					foreach ( [ 'default', 'options' ] as $_key ) {
						if ( isset( $arg[ $_key ] ) ) {
							$yamlify[ $_key ] = $arg[ $_key ];
						}
					}
					if ( ! empty( $yamlify ) ) {
						$long_desc .= Spyc::YAMLDump( $yamlify );
						$long_desc .= '---' . "\n";
					}
					$long_desc .= "\n";
				}
				if ( ! empty( $long_desc ) ) {
					$long_desc = rtrim( $long_desc, "\r\n" );
					$long_desc = '## OPTIONS' . "\n\n" . $long_desc;
					if ( ! empty( $args['longdesc'] ) && is_string( $args['longdesc'] ) ) {
						$long_desc .= "\n\n" . ltrim( $args['longdesc'], "\r\n" );
					}
					$leaf_command->set_longdesc( $long_desc );
				}
			}
		}

		if ( isset( $args['when'] ) && is_string( $args['when'] ) ) {
			self::get_runner()->register_early_invoke( $args['when'], $leaf_command );
		}

		$command_type = $leaf_command instanceof CommandNamespace ? 'namespace' : 'command';
		if ( ! empty( $parent ) ) {
			$sub_command = trim( str_replace( $parent, '', $name ) );
			self::debug( "Adding {$command_type}: {$sub_command} in {$parent} Namespace", 'commands' );
		} else {
			self::debug( "Adding {$command_type}: {$name}", 'commands' );
		}

		$command->add_subcommand( $leaf_name, $leaf_command );

		unset( self::$placeholder_parents[ $full_name ] );

		/**
		 * Action triggered after a command has been added to WP-CLI.
		 */
		self::do_hook( "after_add_command:{$name}" );
		return true;
	}

	/**
	 * Merge the sub-commands of two commands into a single command to keep.
	 *
	 * @param CompositeCommand $command_to_keep Command to merge the sub commands into. This is typically one of the
	 *                                          two others.
	 * @param CompositeCommand $old_command     Command that was already registered.
	 * @param CompositeCommand $new_command     New command that is being added.
	 * @return void
	 */
	private static function merge_sub_commands(
		CompositeCommand $command_to_keep,
		CompositeCommand $old_command,
		CompositeCommand $new_command
	) {
		foreach ( $old_command->get_subcommands() as $subname => $subcommand ) {
			$command_to_keep->add_subcommand( $subname, $subcommand, false );
		}

		foreach ( $new_command->get_subcommands() as $subname => $subcommand ) {
			$command_to_keep->add_subcommand( $subname, $subcommand, true );
		}
	}

	/**
	 * Defer command addition for a sub-command if the parent command is not yet
	 * registered.
	 *
	 * @param string               $name     Name for the sub-command.
	 * @param string               $parent   Name for the parent command.
	 * @param callable             $callable Command implementation as a class, function or closure.
	 * @param array<string, mixed> $args     Optional. See `WP_CLI::add_command()` for details.
	 * @return void
	 */
	private static function defer_command_addition( $name, $parent, $callable, $args = [] ) {
		$args['is_deferred']               = true;
		self::$deferred_additions[ $name ] = [
			'parent'   => $parent,
			'callable' => $callable,
			'args'     => $args,
		];
		self::add_hook(
			"after_add_command:$parent",
			function () use ( $name ) {
				$deferred_additions = WP_CLI::get_deferred_additions();

				if ( ! array_key_exists( $name, $deferred_additions ) || ! is_array( $deferred_additions[ $name ] ) ) {
					return;
				}

				/** @var callable $callable */
				$callable = $deferred_additions[ $name ]['callable'];
				/** @var array<string, mixed> $args */
				$args        = $deferred_additions[ $name ]['args'];
				$was_bundled = array_key_exists( $name, self::$deferred_bundled ) ? self::$deferred_bundled[ $name ] : null;
				WP_CLI::remove_deferred_addition( $name );

				if ( null !== $was_bundled ) {
					$previous_bundled = WP_CLI::is_registering_bundled();
					WP_CLI::set_registering_bundled( $was_bundled );
					try {
						WP_CLI::add_command( $name, $callable, $args );
					} finally {
						WP_CLI::set_registering_bundled( $previous_bundled );
					}
				} else {
					WP_CLI::add_command( $name, $callable, $args );
				}
			}
		);
	}

	/**
	 * Get the list of outstanding deferred command additions.
	 *
	 * @return array<int|string, mixed> Array of outstanding command additions.
	 */
	public static function get_deferred_additions() {
		return self::$deferred_additions;
	}

	/**
	 * Remove a command addition from the list of outstanding deferred additions.
	 *
	 * @param string $name
	 * @return void
	 */
	public static function remove_deferred_addition( $name ) {
		if ( ! array_key_exists( $name, self::$deferred_additions ) ) {
			self::warning( "Trying to remove a non-existent command addition '{$name}'." );
		}

		unset( self::$deferred_additions[ $name ] );
	}

	/**
	 * Check if a command's arguments conflict with global arguments.
	 *
	 * Issues warnings for any command arguments that have the same name as
	 * global WP-CLI arguments (e.g., --debug, --user, --quiet).
	 *
	 * @param string                    $command_name The name of the command being registered.
	 * @param Dispatcher\Subcommand $command      The command object to check.
	 * @return void
	 */
	public static function check_global_arg_conflicts( $command_name, $command ) {
		$synopsis = $command->get_synopsis();
		if ( ! $synopsis ) {
			return;
		}

		// Check if command has opted out of this check
		if ( self::command_skips_global_arg_check( $command ) ) {
			return;
		}

		// Get global argument names from config spec (cached)
		if ( null === self::$global_arg_names ) {
			self::$global_arg_names = [];
			foreach ( self::get_configurator()->get_spec() as $key => $details ) {
				if ( false === $details['runtime'] ) {
					continue;
				}
				if ( isset( $details['deprecated'] ) ) {
					continue;
				}
				if ( isset( $details['hidden'] ) ) {
					continue;
				}
				self::$global_arg_names[] = $key;
			}
		}

		// Parse the command's synopsis to get its argument names
		$synopsis_params = SynopsisParser::parse( $synopsis );
		$conflicts       = [];

		foreach ( $synopsis_params as $param ) {
			// Check assoc and flag types; generic type has no specific name to conflict
			if ( in_array( $param['type'], [ 'assoc', 'flag' ], true ) && isset( $param['name'] ) ) {
				if ( in_array( $param['name'], self::$global_arg_names, true ) ) {
					$conflicts[] = $param['name'];
				}
			}
		}

		// Warn about any conflicts found
		foreach ( $conflicts as $conflict ) {
			self::warning(
				sprintf(
					"The `%s` command is registering an argument '--%s' that conflicts with a global argument of the same name.",
					$command_name,
					$conflict
				)
			);
		}
	}

	/**
	 * Check if a command has opted out of global argument conflict checking.
	 *
	 * Commands can use the @skipglobalargcheck tag in their PHPdoc to disable
	 * the warning for global argument conflicts.
	 *
	 * @param Dispatcher\Subcommand $command The command object to check.
	 * @return bool True if the command should skip the check, false otherwise.
	 */
	private static function command_skips_global_arg_check( $command ) {
		$docparser = $command->get_docparser();

		if ( ! $docparser ) {
			return false;
		}

		return $docparser->has_tag( 'skipglobalargcheck' );
	}

	/**
	 * Display informational message without prefix, and ignore `--quiet`.
	 *
	 * Message is written to STDOUT. `WP_CLI::log()` is typically recommended;
	 * `WP_CLI::line()` is included for historical compat.
	 *
	 * @access public
	 * @category Output
	 *
	 * @param string $message Message to display to the end user.
	 * @param bool   $newline Optional. Whether to append a newline to the end of the message. Default true.
	 * @return void
	 */
	public static function line( $message = '', $newline = true ) {
		echo $message . ( $newline ? "\n" : '' );
	}

	/**
	 * Display informational message without prefix.
	 *
	 * Message is written to STDOUT, or discarded when `--quiet` flag is supplied.
	 *
	 * ```
	 * # `wp cli update` lets user know of each step in the update process.
	 * WP_CLI::log( sprintf( 'Downloading from %s...', $download_url ) );
	 * ```
	 *
	 * @access public
	 * @category Output
	 *
	 * @param string $message Message to write to STDOUT.
	 * @param bool   $newline Optional. Whether to append a newline to the end of the message. Default true.
	 * @return void
	 */
	public static function log( $message, $newline = true ) {
		if ( null === self::$logger ) {
			return;
		}

		self::$logger->info( $message, $newline );
	}

	/**
	 * Display success message prefixed with "Success: ".
	 *
	 * Success message is written to STDOUT, or discarded when `--quiet` flag is supplied.
	 *
	 * Typically recommended to inform user of successful script conclusion.
	 *
	 * ```
	 * # wp rewrite flush expects 'rewrite_rules' option to be set after flush.
	 * flush_rewrite_rules( \WP_CLI\Utils\get_flag_value( $assoc_args, 'hard' ) );
	 * if ( ! get_option( 'rewrite_rules' ) ) {
	 *     WP_CLI::warning( "Rewrite rules are empty." );
	 * } else {
	 *     WP_CLI::success( 'Rewrite rules flushed.' );
	 * }
	 * ```
	 *
	 * @access public
	 * @category Output
	 *
	 * @param string $message Message to write to STDOUT.
	 * @return void
	 */
	public static function success( $message ) {
		if ( null === self::$logger ) {
			return;
		}

		self::$logger->success( $message );
	}

	/**
	 * Display debug message prefixed with "Debug: " when `--debug` is used.
	 *
	 * Debug message is written to STDERR, and includes script execution time.
	 *
	 * Helpful for optionally showing greater detail when needed. Used throughout
	 * WP-CLI bootstrap process for easier debugging and profiling.
	 *
	 * ```
	 * # Called in `WP_CLI\Runner::set_wp_root()`.
	 * private static function set_wp_root( $path ) {
	 *     define( 'ABSPATH', Utils\trailingslashit( $path ) );
	 *     WP_CLI::debug( 'ABSPATH defined: ' . ABSPATH );
	 *     $_SERVER['DOCUMENT_ROOT'] = realpath( $path );
	 * }
	 *
	 * # Debug details only appear when `--debug` is used.
	 * # $ wp --debug
	 * # [...]
	 * # Debug: ABSPATH defined: /srv/www/wordpress-develop.dev/src/ (0.225s)
	 * ```
	 *
	 * @access public
	 * @category Output
	 *
	 * @param string|WP_Error|Exception|Throwable $message Message to write to STDERR.
	 * @param string|bool $group Organize debug message to a specific group.
	 * Use `false` to not group the message.
	 * @return void
	 */
	public static function debug( $message, $group = false ) {
		static $storage = [];

		if ( ! self::$logger ) {
			$storage[] = [ $message, $group ];
			return;
		}

		if ( ! empty( $storage ) ) {
			foreach ( $storage as $entry ) {
				list( $stored_message, $stored_group ) = $entry;
				self::$logger->debug( self::error_to_string( $stored_message ), $stored_group );
			}
			$storage = [];
		}

		self::$logger->debug( self::error_to_string( $message ), $group );
	}

	/**
	 * Display warning message prefixed with "Warning: ".
	 *
	 * Warning message is written to STDERR, or discarded when `--quiet` flag is supplied.
	 *
	 * Use instead of `WP_CLI::debug()` when script execution should be permitted
	 * to continue.
	 *
	 * ```
	 * # `wp plugin activate` skips activation when plugin is network active.
	 * $status = $this->get_status( $plugin->file );
	 * // Network-active is the highest level of activation status
	 * if ( 'active-network' === $status ) {
	 *   WP_CLI::warning( "Plugin '{$plugin->name}' is already network active." );
	 *   continue;
	 * }
	 * ```
	 *
	 * @access public
	 * @category Output
	 *
	 * @param string|WP_Error|Exception|Throwable $message Message to write to STDERR.
	 * @return void
	 */
	public static function warning( $message ) {
		if ( null === self::$logger ) {
			fwrite( STDERR, 'Warning: ' . self::error_to_string( $message ) . "\n" );
			return;
		}

		self::$logger->warning( self::error_to_string( $message ) );
	}

	/**
	 * Display error message prefixed with "Error: " and exit script.
	 *
	 * Error message is written to STDERR. Defaults to halting script execution
	 * with return code 1.
	 *
	 * Use `WP_CLI::warning()` instead when script execution should be permitted
	 * to continue.
	 *
	 * When `--debug` is enabled, this method will also output a backtrace
	 * showing where the error was triggered from, making it easier to identify
	 * problematic code.
	 *
	 * ```
	 * # `wp cache flush` considers flush failure to be a fatal error.
	 * if ( false === wp_cache_flush() ) {
	 *     WP_CLI::error( 'The object cache could not be flushed.' );
	 * }
	 * ```
	 *
	 * @access public
	 * @category Output
	 *
	 * @param string|WP_Error|Exception|Throwable $message Message to write to STDERR.
	 * @param boolean|int                         $exit    True defaults to exit(1).
	 * @return null
	 *
	 * @phpstan-return ($exit is true|positive-int ? never : void)
	 */
	public static function error( $message, $exit = true ) {
		if ( ! isset( self::get_runner()->assoc_args['completions'] ) ) {
			if ( null !== self::$logger ) {
				self::$logger->error( self::error_to_string( $message ) );
			} else {
				fwrite( STDERR, 'Error: ' . self::error_to_string( $message ) . "\n" );
			}
		}

		$return_code = false;
		if ( true === $exit ) {
			$return_code = 1;
		} elseif ( is_int( $exit ) && $exit >= 1 ) {
			$return_code = $exit;
		}

		if ( $return_code ) {
			self::debug_backtrace_on_exit();
			if ( self::$capture_exit ) {
				throw new ExitException( '', $return_code );
			}
			self::$is_halting = true;
			// phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- Implements WP_CLI::error() termination after capture_exit handling.
			exit( $return_code );
		}
	}

	/**
	 * Halt script execution with a specific return code.
	 *
	 * Permits script execution to be overloaded by `WP_CLI::runcommand()`
	 *
	 * When `--debug` is enabled, this method will also output a backtrace
	 * showing where the halt was triggered from, making it easier to identify
	 * the cause of early termination.
	 *
	 * @access public
	 * @category Output
	 *
	 * @param integer $return_code
	 * @return never
	 */
	public static function halt( $return_code ) {
		self::debug_backtrace_on_exit();
		if ( self::$capture_exit ) {
			throw new ExitException( '', $return_code );
		}
		self::$is_halting = true;
		// phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- Implements WP_CLI::halt().
		exit( $return_code );
	}

	/**
	 * Whether WP-CLI itself is deliberately exiting, e.g. via WP_CLI::error(),
	 * WP_CLI::halt() or a declined WP_CLI::confirm() prompt.
	 *
	 * Useful in shutdown functions to tell an intentional exit apart from
	 * a plugin or theme ending the process early. Not part of the public API.
	 *
	 * @return bool
	 */
	public static function is_halting() {
		return self::$is_halting;
	}

	/**
	 * Display a multi-line error message in a red box. Doesn't exit script.
	 *
	 * Error message is written to STDERR.
	 *
	 * @access public
	 * @category Output
	 *
	 * @param array<string|\WP_Error|\Exception|\Throwable> $message_lines Multi-line error message to be displayed.
	 * @return void
	 */
	public static function error_multi_line( $message_lines ) {
		if ( null === self::$logger ) {
			return;
		}

		if ( ! isset( self::get_runner()->assoc_args['completions'] ) && is_array( $message_lines ) ) {
			self::$logger->error_multi_line(
				array_map(
					static function ( $message ) {
						return self::error_to_string( $message );
					},
					$message_lines
				)
			);
		}
	}

	/**
	 * Ask for confirmation before running a destructive operation.
	 *
	 * If 'y' is provided to the question, the script execution continues. If
	 * 'n' or any other response is provided to the question, script exits.
	 *
	 * If STDIN ends before there is a response, or if it is not a terminal and
	 * there is no response within a minute, nobody made a decision and the script
	 * exits with an error.
	 *
	 * ```
	 * # `wp db drop` asks for confirmation before dropping the database.
	 *
	 * WP_CLI::confirm( "Are you sure you want to drop the database?", $assoc_args );
	 * ```
	 *
	 * @access public
	 * @category Input
	 *
	 * @param string               $question Question to display before the prompt.
	 * @param array<string, mixed> $assoc_args Skips prompt if 'yes' is provided.
	 * @return void
	 */
	public static function confirm( $question, $assoc_args = [] ) {
		if ( ! Utils\get_flag_value( $assoc_args, 'yes' ) ) {
			fwrite( STDOUT, $question . ' [y/n] ' );

			$answer = self::has_pending_input() ? fgets( STDIN ) : false;

			if ( false === $answer ) {
				fwrite( STDOUT, PHP_EOL );

				$message = 'No response to the confirmation prompt, so the operation was not performed.';

				// Callers that don't pass on any arguments don't support `--yes` either.
				if ( func_num_args() > 1 ) {
					$message .= ' Pass --yes to skip the prompt.';
				}

				self::error( $message );
			}

			if ( 'y' !== strtolower( trim( $answer ) ) ) {
				self::halt( 0 );
			}
		}
	}

	/**
	 * Wait until there is something to read from STDIN.
	 *
	 * Without a terminal, STDIN can be a pipe that is kept open but never written
	 * to, as is common for CI runners. Reading from it would block forever.
	 *
	 * @return bool False if nothing was received in time. True otherwise, including
	 *              when STDIN has ended or when waiting is not supported.
	 */
	private static function has_pending_input() {
		// An earlier read can have buffered more than it returned. This also needs to come
		// first because stream_isatty() warns about buffered data on older PHP versions.
		if ( stream_get_meta_data( STDIN )['unread_bytes'] > 0 ) {
			return true;
		}

		if ( stream_isatty( STDIN ) ) {
			return true;
		}

		$timeout = getenv( 'WP_CLI_TEST_CONFIRM_TIMEOUT' );
		$read    = [ STDIN ];
		$write   = null;
		$except  = null;

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Warns when interrupted by a signal.
		return 0 !== @stream_select( $read, $write, $except, is_numeric( $timeout ) ? (int) $timeout : 60 );
	}

	/**
	 * Read value from a positional argument or from STDIN.
	 *
	 * @param array<int|string, scalar|null> $args The list of positional arguments.
	 * @param int                            $index At which position to check for the value.
	 *
	 * @return string
	 */
	public static function get_value_from_arg_or_stdin( $args, $index ) {
		if ( isset( $args[ $index ] ) ) {
			$raw_value = (string) $args[ $index ];
		} else {
			// We don't use file_get_contents() here because it doesn't handle
			// Ctrl-D properly, when typing in the value interactively.
			$raw_value = '';
			$line      = fgets( STDIN );

			while ( false !== $line ) {
				$raw_value .= $line;
				$line       = fgets( STDIN );
			}
		}

		return $raw_value;
	}

	/**
	 * Read a value, from various formats.
	 *
	 * @access public
	 * @category Input
	 *
	 * @param string               $raw_value
	 * @param array<string, mixed> $assoc_args
	 * @return mixed
	 */
	public static function read_value( $raw_value, $assoc_args = [] ) {
		if ( Utils\get_flag_value( $assoc_args, 'format' ) === 'json' ) {
			$value = json_decode( $raw_value, true );
			if ( null === $value ) {
				self::error( sprintf( 'Invalid JSON: %s', $raw_value ) );
			}
		} else {
			$value = $raw_value;
		}

		return $value;
	}

	/**
	 * Display a value, in various formats
	 *
	 * @param mixed                $value Value to display.
	 * @param array<string, mixed> $assoc_args Arguments passed to the command, determining format.
	 * @return void
	 */
	public static function print_value( $value, $assoc_args = [] ) {
		$raw_format = Utils\get_flag_value( $assoc_args, 'format', '' );
		$format     = is_scalar( $raw_format ) ? (string) $raw_format : '';

		$_value = \WP_CLI\Formatter::format_single_value( $value, $format );

		echo $_value . "\n";
	}

	/**
	 * Convert a WP_Error or Exception into a string
	 *
	 * @param string|WP_Error|Exception|Throwable $errors
	 * @throws InvalidArgumentException
	 *
	 * @return string
	 */
	public static function error_to_string( $errors ) {
		if ( is_string( $errors ) ) {
			return $errors;
		}

		// Only json_encode() the data when it needs it.
		$render_data = function ( $data ) {
			if ( is_array( $data ) || is_object( $data ) ) {
				return json_encode( $data );
			}

			return '"' . ( is_scalar( $data ) ? $data : '' ) . '"';
		};

		if ( $errors instanceof WP_Error ) {
			foreach ( $errors->get_error_messages() as $message ) {
				if ( $errors->get_error_data() ) {
					return $message . ' ' . (string) $render_data( $errors->get_error_data() );
				}

				return $message;
			}
		}

		if ( $errors instanceof Throwable ) {
			return get_class( $errors ) . ': ' . $errors->getMessage();
		}

		throw new InvalidArgumentException(
			sprintf(
				"Unsupported argument type passed to WP_CLI::error_to_string(): '%s'",
				gettype( $errors )
			)
		);
	}

	/**
	 * Output debug backtrace information when --debug is enabled.
	 *
	 * This is called when WP_CLI is about to exit (via error() or halt())
	 * to help identify where the exit originated from.
	 *
	 * @access private
	 * @return void
	 */
	private static function debug_backtrace_on_exit() {
		// Only output backtrace when debug mode is enabled.
		if ( ! self::$logger || ! self::get_config( 'debug' ) ) {
			return;
		}

		$backtrace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS );

		// Skip the first few frames (this method, error/halt method, etc.).
		$skip_frames = 0;
		foreach ( $backtrace as $index => $frame ) {
			// Skip internal WP_CLI methods.
			if ( isset( $frame['class'] ) && 'WP_CLI' === $frame['class'] &&
				in_array( $frame['function'], [ 'debug_backtrace_on_exit', 'error', 'halt' ], true ) ) {
				$skip_frames = $index + 1;
				continue;
			}
			break;
		}

		// Get the first relevant frame (where the error/halt was called from).
		if ( isset( $backtrace[ $skip_frames ] ) ) {
			$frame = $backtrace[ $skip_frames ];
			$file  = $frame['file'] ?? 'unknown';
			$line  = $frame['line'] ?? 'unknown';

			self::debug( "Script called exit from: {$file}:{$line}", 'bootstrap' );

			// Output a limited backtrace (first 5 frames after skipping internal ones).
			$backtrace_output = [];
			$max_frames       = 5;
			$frame_count      = 0;
			$backtrace_count  = count( $backtrace );

			for ( $i = $skip_frames; $i < $backtrace_count && $frame_count < $max_frames; $i++ ) {
				$frame = $backtrace[ $i ];
				$func  = $frame['function'];

				if ( isset( $frame['class'] ) ) {
					$func = $frame['class'] . ( $frame['type'] ?? '::' ) . $func;
				}

				$file = $frame['file'] ?? 'unknown';
				$line = $frame['line'] ?? '?';

				$backtrace_output[] = "  #{$frame_count} {$func}() called at [{$file}:{$line}]";
				++$frame_count;
			}

			if ( ! empty( $backtrace_output ) ) {
				self::debug( "Backtrace:\n" . implode( "\n", $backtrace_output ), 'bootstrap' );
			}
		}
	}

	/**
	 * Launch an arbitrary external process that takes over I/O.
	 *
	 * ```
	 * # `wp core download` falls back to the `tar` binary when PharData isn't available
	 * if ( ! class_exists( 'PharData' ) ) {
	 *     $cmd = "tar xz --strip-components=1 --directory=%s -f $tarball";
	 *     WP_CLI::launch( Utils\esc_cmd( $cmd, $dest ) );
	 *     return;
	 * }
	 * ```
	 *
	 * @access public
	 * @category Execution
	 *
	 * @param string $command External process to launch.
	 * @param boolean $exit_on_error Whether to exit if the command returns an elevated return code.
	 * @param boolean $return_detailed Whether to return an exit status (default) or detailed execution results.
	 * @return int|ProcessRun The command exit status, or a ProcessRun object for full details.
	 *
	 * @phpstan-return ($return_detailed is true ? ProcessRun : int)
	 */
	public static function launch( $command, $exit_on_error = true, $return_detailed = false ) {
		Utils\check_proc_available( 'launch' );

		// Forward environment variables when available so child processes can still
		// read DB_* (and other) values via getenv() / $_ENV in wp-config.php.
		// Merge OS-level getenv() with $_ENV so partial $_ENV population (e.g.
		// phpdotenv under variables_order=GPCS) does not wipe PATH/HOME/etc.
		$env = [];
		if ( ! empty( $_ENV ) ) {
			$env = getenv();
			foreach ( $_ENV as $key => $value ) {
				if ( is_string( $key ) && is_scalar( $value ) ) {
					$env[ $key ] = (string) $value;
				}
			}
		}

		if ( ! empty( $env ) ) {
			$proc = Process::create( $command, null, $env );
		} else {
			// $_ENV is empty -> use null to inherit full parent environment.
			$proc = Process::create( $command, null, null );
		}

		$results = $proc->run();

		if ( -1 === $results->return_code ) {
			self::warning( "Spawned process returned exit code {$results->return_code}, which could be caused by a custom compiled version of PHP that uses the --enable-sigchild option." );
		}

		if ( $results->return_code && $exit_on_error ) {
			self::halt( $results->return_code );
		}

		if ( $return_detailed ) {
			return $results;
		}

		return $results->return_code;
	}

	/**
	 * Run a WP-CLI command in a new process reusing the current runtime arguments.
	 *
	 * Use `WP_CLI::runcommand()` instead, which is easier to use and works better.
	 *
	 * Note: While this command does persist a limited set of runtime arguments
	 * (`path`, `url`, `user`, `allow-root` and `trust-project-config`),
	 * it *does not* persist environment variables. Practically speaking, WP-CLI
	 * packages won't be loaded when using WP_CLI::launch_self() because the
	 * launched process doesn't have access to the current process $HOME.
	 *
	 * @access public
	 * @category Execution
	 *
	 * @param string               $command WP-CLI command to call.
	 * @param array<int, string>   $args Positional arguments to include when calling the command.
	 * @param array<string, mixed> $assoc_args Associative arguments to include when calling the command.
	 * @param bool                 $exit_on_error Whether to exit if the command returns an elevated return code.
	 * @param bool                 $return_detailed Whether to return an exit status (default) or detailed execution results.
	 * @param array<string, mixed> $runtime_args Override one or more global args (path,url,user,allow-root)
	 * @return int|ProcessRun The command exit status, or a ProcessRun instance
	 *
	 * @phpstan-return ($return_detailed is false ? int : ProcessRun)
	 */
	public static function launch_self( $command, $args = [], $assoc_args = [], $exit_on_error = true, $return_detailed = false, $runtime_args = [] ) {
		$reused_runtime_args = [
			'path',
			'url',
			'user',
			'allow-root',
		];

		foreach ( $reused_runtime_args as $key ) {
			if ( isset( $runtime_args[ $key ] ) ) {
				$assoc_args[ $key ] = $runtime_args[ $key ];
				continue;
			}

			$value = self::get_runner()->config[ $key ];
			if ( $value ) {
				$assoc_args[ $key ] = $value;
			}
		}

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
		$config_path = escapeshellarg( $config_path );

		$args       = implode( ' ', array_map( 'escapeshellarg', (array) $args ) );
		$assoc_args = Utils\assoc_args_to_str( $assoc_args );

		// Pass on an explicit trust decision. It goes before the command so that
		// it stays a global flag in strict args mode.
		$runtime_config = (array) self::get_runner()->runtime_config;
		$trust_args     = isset( $runtime_config['trust-project-config'] )
			? Utils\assoc_args_to_str( [ 'trust-project-config' => $runtime_config['trust-project-config'] ] )
			: '';

		// A leading @alias has to stay the first argument, as in runcommand().
		$alias_prefix = '';
		if ( '' !== $trust_args
			&& preg_match( '/^(\S+)(?:[ \t]+(.*))?\z/s', ltrim( $command ), $matches )
			&& preg_match( '#' . Configurator::ALIAS_REGEX . '#', $matches[1] )
		) {
			$alias_prefix = ' ' . $matches[1];
			$command      = $matches[2] ?? '';
		}

		$full_command = "WP_CLI_CONFIG_PATH={$config_path} {$php_bin} {$script_path}{$alias_prefix}{$trust_args} {$command} {$args} {$assoc_args}";

		return self::launch( $full_command, $exit_on_error, $return_detailed );
	}

	/**
	 * Get the path to the PHP binary used when executing WP-CLI.
	 *
	 * Environment values permit specific binaries to be indicated.
	 *
	 * Note: moved to Utils, left for BC.
	 *
	 * @access public
	 * @category System
	 *
	 * @return string
	 */
	public static function get_php_binary() {
		return Utils\get_php_binary();
	}

	/**
	 * Confirm that a global configuration parameter does exist.
	 *
	 * @access public
	 * @category Input
	 *
	 * @param string $key Config parameter key to check.
	 *
	 * @return bool
	 */
	public static function has_config( $key ) {
		return array_key_exists( $key, self::get_runner()->config );
	}

	/**
	 * Get values of global configuration parameters.
	 *
	 * Provides access to `--path=<path>`, `--url=<url>`, and other values of
	 * the [global configuration parameters](https://make.wordpress.org/cli/handbook/references/config/).
	 *
	 * ```
	 * WP_CLI::log( 'The --url=<url> value is: ' . WP_CLI::get_config( 'url' ) );
	 * ```
	 *
	 * @access public
	 * @category Input
	 *
	 * @param string $key Get value for a specific global configuration parameter.
	 * @return mixed
	 *
	 * @phpstan-param key-of<GlobalConfig> $key
	 * @phpstan-return ($key is null ? GlobalConfig : value-of<GlobalConfig>)
	 */
	public static function get_config( $key = null ) {
		if ( null === $key ) {
			return self::get_runner()->config;
		}

		if ( ! self::has_config( $key ) ) {
			self::warning( "Unknown config option '$key'." );
			return null;
		}

		return self::get_runner()->config[ $key ];
	}

	/**
	 * Run a WP-CLI command.
	 *
	 * Launches a new child process to run a specified WP-CLI command.
	 * Optionally:
	 *
	 * * Run the command in an existing process.
	 * * Prevent halting script execution on error.
	 * * Capture and return STDOUT, or full details about command execution.
	 * * Parse JSON output if the command rendered it.
	 * * Include additional arguments that are passed to the command.
	 *
	 * When launching a new process, the global runtime arguments of the parent
	 * process are passed before `$command`. Single-value arguments (such as
	 * `--path`, `--url` or `--user`) set in `$command` override the parent's value.
	 * List arguments (`--require`, `--exec`, `--ssh-args`) accumulate, with the
	 * parent's values applied first.
	 *
	 * ```
	 * $options = array(
	 *   'return'       => true,                // Return 'STDOUT'; use 'all' for full object.
	 *   'parse'        => 'json',              // Parse captured STDOUT to JSON array.
	 *   'launch'       => false,               // Reuse the current process.
	 *   'exit_error'   => true,                // Halt script execution on error.
	 *   'command_args' => [ '--skip-themes' ], // Additional arguments to be passed to the $command.
	 * );
	 * $plugins = WP_CLI::runcommand( 'plugin list --format=json', $options );
	 * ```
	 *
	 * @access public
	 * @category Execution
	 *
	 * @param string $command WP-CLI command to run, including arguments.
	 * @param array<string, mixed> $options {
	 *     Configuration options for command execution.
	 *
	 *     @type bool        $launch       Launches a new process (true) or reuses the existing process (false). Default: true.
	 *     @type bool        $exit_error   Halts the script on error. Default: true.
	 *     @type bool|string $return       Returns output as an object when set to 'all' (string), return just the 'stdout', 'stderr', or 'return_code' (string) of command, or print directly to stdout/stderr (false). Default: false.
	 *     @type bool|string $parse        Parse returned output as 'json' (string); otherwise, output is unchanged (false). Default: false.
	 *     @type array       $command_args Contains additional command line arguments for the command. Each element represents a single argument. Default: empty array.
	 * }
	 * @return mixed
	 */
	public static function runcommand( $command, $options = [] ) {
		$defaults     = [
			'launch'       => true,  // Launch a new process, or reuse the existing.
			'exit_error'   => true,  // Exit on error by default.
			'return'       => false, // Capture and return output, or render in realtime.
			'parse'        => false, // Parse returned output as a particular format.
			'command_args' => [],    // Include optional command arguments.
		];
		$options      = array_merge( $defaults, $options );
		$launch       = $options['launch'];
		$exit_error   = $options['exit_error'];
		$return       = $options['return'];
		$parse        = $options['parse'];
		$command_args = $options['command_args'];

		if ( is_array( $command_args ) && ! empty( $command_args ) ) {
			$command .= ' ' . implode(
				' ',
				array_map(
					function ( $v ) {
						return is_scalar( $v ) ? (string) $v : '';
					},
					$command_args
				)
			);
		}

		$retval = null;
		if ( $launch ) {
			Utils\check_proc_available( 'launch option' );

			$descriptors = [
				0 => STDIN,
				1 => STDOUT,
				2 => STDERR,
			];

			if ( $return ) {
				$descriptors = [
					0 => STDIN,
					1 => [ 'pipe', 'w' ],
					// @phpstan-ignore staticMethod.internal (WP_CLI is in the global namespace)
					2 => Process::stderr_descriptor(),
				];
			}

			/**
			 * @var string[] $argv
			 */
			$argv = $GLOBALS['argv'];

			/**
			 * @var array<resource> $descriptors
			 */

			$php_bin     = escapeshellarg( Utils\get_php_binary() );
			$script_path = escapeshellarg( $argv[0] );

			// Persist runtime arguments to the child process; command-level single values
			// override them, while list arguments (--require, --exec, --ssh-args) accumulate.
			// Reuse the runner's parsed runtime config rather than re-parsing raw
			// $argv, since Runner::init_config() strips a leading @alias first
			// (which otherwise breaks global flag parsing in WP_CLI_STRICT_ARGS_MODE).
			$runtime_config = (array) self::get_runner()->runtime_config;

			$alias           = self::get_runner()->alias;
			$alias_prefix    = '';
			$trimmed_command = ltrim( $command );
			if ( preg_match( '/^(\S+)(?:[ \t]+(.*))?\z/s', $trimmed_command, $matches )
				&& preg_match( '#' . Configurator::ALIAS_REGEX . '#', $matches[1] )
			) {
				// Keep an explicit child @alias before inherited runtime flags so
				// Runner::init_config() recognizes it, and drop any inherited
				// --alias flag so it cannot override the child's alias.
				$alias_prefix = $matches[1] . ' ';
				$command      = $matches[2] ?? '';
				unset( $runtime_config['alias'] );
			} elseif ( null !== $alias && '@' !== substr( $trimmed_command, 0, 1 ) ) {
				$alias_prefix = '@' . $alias . ' ';
			}

			$runtime_config = Utils\assoc_args_to_str( $runtime_config );

			$runcommand = "{$php_bin} {$script_path} {$alias_prefix}{$runtime_config} {$command}";

			/**
			 * @phpstan-var array<int, resource> $pipes
			 */
			$pipes = [];

			// The child process inherits the current working directory, so it is not
			// passed along explicitly: as of PHP 8.3 that makes the spawn fail
			// outright whenever the child cannot enter that directory.
			$proc = Utils\proc_open_compat( $runcommand, $descriptors, $pipes );

			if ( ! $proc ) {
				self::error( "Failed to launch a new process for the command: {$command}" );
			}

			$stdout = '';
			$stderr = '';

			if ( $return ) {
				// @phpstan-ignore staticMethod.internal (WP_CLI is in the global namespace)
				list( $stdout, $stderr, $return_code ) = Process::finish_capture( $proc, $pipes, $descriptors[2] );
			} else {
				$return_code = proc_close( $proc );
			}
			if ( -1 === $return_code ) {
				self::warning( 'Spawned process returned exit code -1, which could be caused by a custom compiled version of PHP that uses the --enable-sigchild option.' );
			} elseif ( $return_code && $exit_error ) {
				self::halt( $return_code );
			}
			if ( true === $return || 'stdout' === $return ) {
				$retval = trim( $stdout );
			} elseif ( 'stderr' === $return ) {
				$retval = trim( $stderr );
			} elseif ( 'return_code' === $return ) {
				$retval = $return_code;
			} elseif ( 'all' === $return ) {
				$retval = (object) [
					'stdout'      => trim( $stdout ),
					'stderr'      => trim( $stderr ),
					'return_code' => $return_code,
				];
			}
		} else {
			$configurator              = self::get_configurator();
			$argv                      = Utils\parse_str_to_argv( $command );
			list( $args, $assoc_args ) = $configurator->parse_args( $argv );
			$existing_logger           = self::$logger;
			$execution_logger          = null;
			if ( $return ) {
				$execution_logger = new Execution();
				self::$logger     = $execution_logger;
				$execution_logger->ob_start();
			}
			$existing_capture_exit = self::$capture_exit;
			if ( ! $exit_error ) {
				self::$capture_exit = true;
			}
			try {
				self::get_runner()->run_command(
					$args,
					$assoc_args,
					[
						'back_compat_conversions' => true,
					]
				);
				$return_code = 0;
			} catch ( ExitException $e ) {
				$return_code = $e->getCode();
				if ( $exit_error && $return_code ) {
					throw $e;
				}
			} finally {
				self::$capture_exit = $existing_capture_exit;
				if ( null !== $execution_logger ) {
					$execution_logger->ob_end();
					self::$logger = $existing_logger;
				}
			}
			if ( null !== $execution_logger ) {
				$stdout = $execution_logger->stdout;
				$stderr = $execution_logger->stderr;
				if ( true === $return || 'stdout' === $return ) {
					$retval = trim( $stdout );
				} elseif ( 'stderr' === $return ) {
					$retval = trim( $stderr );
				} elseif ( 'return_code' === $return ) {
					$retval = $return_code;
				} elseif ( 'all' === $return ) {
					$retval = (object) [
						'stdout'      => trim( $stdout ),
						'stderr'      => trim( $stderr ),
						'return_code' => $return_code,
					];
				}
			}
		}
		if ( ( true === $return || 'stdout' === $return ) && 'json' === $parse ) {
			$retval = json_decode( $retval, true );
		}
		return $retval;
	}

	/**
	 * Run a given command within the current process using the same global
	 * parameters.
	 *
	 * Use `WP_CLI::runcommand()` instead, which is easier to use and works better.
	 *
	 * To run a command using a new process with the same global parameters,
	 * use WP_CLI::launch_self(). To run a command using a new process with
	 * different global parameters, use WP_CLI::launch().
	 *
	 * ```
	 * ob_start();
	 * WP_CLI::run_command( array( 'cli', 'cmd-dump' ) );
	 * $ret = ob_get_clean();
	 * ```
	 *
	 * @access public
	 * @category Execution
	 *
	 * @param array<int, string>   $args Positional arguments including command name.
	 * @param array<string, mixed> $assoc_args
	 * @return void
	 */
	public static function run_command( $args, $assoc_args = [] ) {
		self::get_runner()->run_command( $args, $assoc_args );
	}



	// DEPRECATED STUFF.

	/**
	 * @return void
	 */
	public static function add_man_dir() {
		trigger_error( 'WP_CLI::add_man_dir() is deprecated. Add docs inline.', E_USER_WARNING );
	}

	// back-compat.
	/**
	 * @param string $str
	 * @return void
	 */
	public static function out( $str ) {
		fwrite( STDOUT, $str );
	}

	// back-compat.
	/**
	 * @param string        $name
	 * @param object|string $class
	 * @return void
	 */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Deprecated method.
	public static function addCommand( $name, $class ) {
		trigger_error(
			sprintf(
				'wp %s: %s is deprecated. use WP_CLI::add_command() instead.',
				$name,
				__FUNCTION__
			),
			E_USER_WARNING
		);
		self::add_command( $name, $class );
	}
}
