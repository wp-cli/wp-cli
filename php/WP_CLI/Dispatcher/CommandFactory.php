<?php

namespace WP_CLI\Dispatcher;

use Closure;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use WP_CLI;
use WP_CLI\DocParser;
use WP_CLI\Utils;

/**
 * Creates CompositeCommand or Subcommand instances.
 *
 * @package WP_CLI
 */
class CommandFactory {

	/**
	 * Cache of file contents, indexed by filename. Only used if opcache.save_comments is disabled.
	 *
	 * @var array<string, array<int, string>>
	 */
	private static $file_contents = [];

	/**
	 * Create a new CompositeCommand (or Subcommand if class has __invoke())
	 *
	 * @param string                                              $name       Represents how the command should be invoked
	 * @param string|callable-string|callable|array<mixed>|object $callable   A subclass of WP_CLI_Command, a function, or a closure
	 * @param RootCommand|CompositeCommand                        $parent     The new command's parent Composite (or Root) command
	 * @param bool                                                $is_bundled Optional. Whether the command is bundled with WP-CLI. Default false.
	 * @return Subcommand|CompositeCommand|CommandNamespace
	 */
	public static function create( $name, $callable, $parent, $is_bundled = false ) {
		if ( is_string( $callable ) && false !== strpos( $callable, '::' ) ) {
			$callable = explode( '::', $callable, 2 );
		}

		if ( ( is_object( $callable ) && ( $callable instanceof Closure ) )
			|| ( is_string( $callable ) && function_exists( $callable ) ) ) {
			$reflection = new ReflectionFunction( $callable );
			$command    = self::create_subcommand( $parent, $name, $callable, $reflection, $is_bundled );
		} elseif ( is_array( $callable ) && ( is_callable( $callable ) || Utils\is_valid_class_and_method_pair( $callable ) ) ) {
			/** @var array{0:object|class-string,1:string} $callable */
			$reflection = new ReflectionClass( $callable[0] );
			$command    = self::create_subcommand(
				$parent,
				$name,
				[ $callable[0], $callable[1] ],
				$reflection->getMethod( $callable[1] ),
				$is_bundled
			);
		} else {
			/**
			 * @var class-string $callable
			 */
			$reflection = new ReflectionClass( $callable );
			if ( $reflection->isSubclassOf( '\WP_CLI\Dispatcher\CommandNamespace' ) ) {
				$command = self::create_namespace( $parent, $name, $callable, $is_bundled );
			} elseif ( $reflection->hasMethod( '__invoke' ) ) {
				$class   = is_object( $callable ) ? $callable : $reflection->name;
				$command = self::create_subcommand(
					$parent,
					$name,
					[ $class, '__invoke' ],
					$reflection->getMethod( '__invoke' ),
					$is_bundled
				);
			} else {
				$command = self::create_composite_command( $parent, $name, $callable, $is_bundled );
			}
		}

		return $command;
	}

	/**
	 * Clear the file contents cache.
	 *
	 * @return void
	 */
	public static function clear_file_contents_cache() {
		self::$file_contents = [];
	}

	/**
	 * Create a new Subcommand instance.
	 *
	 * @param RootCommand|CompositeCommand                        $parent     The new command's parent Composite command.
	 * @param string|false                                        $name       Represents how the command should be invoked.
	 *                                                                        If false, will be determined from the documented subject, represented by `$reflection`.
	 * @param mixed                                               $callable   A callable function or closure, or class name and method
	 * @param ReflectionClass|ReflectionMethod|ReflectionFunction $reflection Reflection instance, for doc parsing
	 * @param bool                                                $is_bundled Optional. Whether the command is bundled with WP-CLI. Default false.
	 * @return Subcommand
	 *
	 * @template T of object
	 * @phpstan-param ReflectionClass<T>|ReflectionMethod|ReflectionFunction $reflection
	 */
	private static function create_subcommand( $parent, $name, $callable, $reflection, $is_bundled = false ) {
		$doc_comment = self::get_doc_comment( $reflection );
		$docparser   = new DocParser( $doc_comment ?: '' );

		if ( is_array( $callable ) ) {
			if ( ! $name ) {
				$name = $docparser->get_tag( 'subcommand' );
			}

			if ( ! $name ) {
				$name = $reflection->name;
			}
		}
		if ( ! $doc_comment ) {
			WP_CLI::debug( null === $doc_comment ? "Failed to get doc comment for {$name}." : "No doc comment for {$name}.", 'commandfactory' );
		}

		$is_static = $reflection instanceof ReflectionMethod && $reflection->isStatic();

		$when_invoked = function ( $args, $assoc_args ) use ( $callable, $is_static ) {
			if ( is_array( $callable ) ) {
				if ( is_string( $callable[0] ) && ! $is_static ) {
					$callable[0] = new $callable[0]();
				}

				/**
				 * @var callable $command
				 */
				$command = [ $callable[0], $callable[1] ];

				call_user_func( $command, $args, $assoc_args );
			} else {
				/**
				 * @var callable $callable
				 */
				call_user_func( $callable, $args, $assoc_args );
			}
		};

		/**
		 * @var string $name
		 */

		$subcommand = new Subcommand( $parent, $name, $docparser, $when_invoked );

		if ( ! $reflection instanceof ReflectionClass ) {
			$subcommand->set_callable_has_parameters( $reflection->getNumberOfParameters() > 0 );
		}

		if ( $is_bundled ) {
			$subcommand->set_bundled( true );
		}

		// Check for global argument conflicts
		$path         = \WP_CLI\Dispatcher\get_path( $subcommand );
		$command_name = implode( ' ', array_slice( $path, 1 ) );
		\WP_CLI::check_global_arg_conflicts( $command_name, $subcommand );

		return $subcommand;
	}

	/**
	 * Create a new Composite command instance.
	 *
	 * @param RootCommand|CompositeCommand $parent     The new command's parent Root or Composite command
	 * @param string                       $name       Represents how the command should be invoked
	 * @param class-string                 $callable
	 * @param bool                         $is_bundled Optional. Whether the command is bundled with WP-CLI. Default false.
	 * @return CompositeCommand
	 */
	private static function create_composite_command( $parent, $name, $callable, $is_bundled = false ) {
		$reflection  = new ReflectionClass( $callable );
		$doc_comment = self::get_doc_comment( $reflection );
		if ( ! $doc_comment ) {
			WP_CLI::debug( null === $doc_comment ? "Failed to get doc comment for {$name}." : "No doc comment for {$name}.", 'commandfactory' );

			$doc_comment = '';
		}
		$docparser = new DocParser( $doc_comment );

		$container = new CompositeCommand( $parent, $name, $docparser );

		if ( $is_bundled ) {
			$container->set_bundled( true );
		}

		foreach ( $reflection->getMethods() as $method ) {
			if ( ! self::is_good_method( $method ) ) {
				continue;
			}

			$class      = is_object( $callable ) ? $callable : $reflection->name;
			$subcommand = self::create_subcommand( $container, false, [ $class, $method->name ], $method, $is_bundled );

			$subcommand_name = $subcommand->get_name();

			$container->add_subcommand( $subcommand_name, $subcommand );
		}

		return $container;
	}

	/**
	 * Create a new command namespace instance.
	 *
	 * @param RootCommand|CompositeCommand $parent     The new namespace's parent Root or Composite command.
	 * @param string                       $name       Represents how the command should be invoked
	 * @param class-string                 $callable
	 * @param bool                         $is_bundled Optional. Whether the namespace is bundled with WP-CLI. Default false.
	 * @return CommandNamespace
	 */
	private static function create_namespace( $parent, $name, $callable, $is_bundled = false ) {
		$reflection  = new ReflectionClass( $callable );
		$doc_comment = self::get_doc_comment( $reflection );
		if ( ! $doc_comment ) {
			WP_CLI::debug( null === $doc_comment ? "Failed to get doc comment for {$name}." : "No doc comment for {$name}.", 'commandfactory' );

			$doc_comment = '';
		}

		$docparser = new DocParser( $doc_comment );

		$namespace = new CommandNamespace( $parent, $name, $docparser );

		if ( $is_bundled ) {
			$namespace->set_bundled( true );
		}

		return $namespace;
	}

	/**
	 * Check whether a method is actually callable.
	 *
	 * @param ReflectionMethod $method
	 * @return bool
	 */
	private static function is_good_method( $method ) {
		return $method->isPublic() && ! $method->isStatic() && 0 !== strpos( $method->getName(), '__' );
	}

	/**
	 * Gets the document comment. Caters for PHP directive `opcache.save comments` being disabled.
	 *
	 * @param ReflectionMethod|ReflectionClass|ReflectionFunction $reflection Reflection instance.
	 * @return string|false|null Doc comment string if any, false if none (same as `Reflection*::getDocComment()`), null if error.
	 *
	 * @template T of object
	 * @phpstan-param ReflectionClass<T>|ReflectionMethod|ReflectionFunction $reflection
	 */
	private static function get_doc_comment( $reflection ) {
		$contents    = null;
		$doc_comment = $reflection->getDocComment();

		if ( false !== $doc_comment || ! ( ini_get( 'opcache.enable_cli' ) && ! ini_get( 'opcache.save_comments' ) ) ) { // phpcs:ignore PHPCompatibility.IniDirectives.NewIniDirectives
			// Either have doc comment, or no doc comment and save comments enabled - standard situation.
			if ( ! getenv( 'WP_CLI_TEST_GET_DOC_COMMENT' ) ) {
				return $doc_comment;
			}
		}

		$filename = $reflection->getFileName();

		if ( $filename ) {
			if ( isset( self::$file_contents[ $filename ] ) ) {
				$contents = self::$file_contents[ $filename ];
			} elseif ( is_readable( $filename ) ) {
				$contents = file_get_contents( $filename );
				if ( is_string( $contents ) && '' !== $contents ) {
					$contents                         = explode( "\n", $contents );
					self::$file_contents[ $filename ] = $contents;
				}
			}
		}

		if ( ! empty( $contents ) ) {
			return self::extract_last_doc_comment( implode( "\n", array_slice( $contents, 0, $reflection->getStartLine() ?: 0 ) ) );
		}

		WP_CLI::debug( "Could not read contents for filename '{$filename}'.", 'commandfactory' );
		return null;
	}

	/**
	 * Returns the last doc comment if any in `$content`.
	 *
	 * @param string $content The content, which should end at the class or function declaration.
	 * @return string|false The last doc comment if any, or false if none.
	 */
	private static function extract_last_doc_comment( $content ) {
		$content         = trim( $content );
		$comment_end_pos = strrpos( $content, '*/' );

		if ( false === $comment_end_pos ) {
			return false;
		}

		// Make sure comment end belongs to this class/function.
		if ( preg_match_all( '/(?:^|[\s;}])(?:class|function)\s+/', substr( $content, $comment_end_pos + 2 ), $dummy /*needed for PHP 5.3*/ ) > 1 ) {
			return false;
		}

		$content           = substr( $content, 0, $comment_end_pos + 2 );
		$comment_start_pos = strrpos( $content, '/**' );

		if ( false === $comment_start_pos || ( $comment_start_pos + 2 ) === $comment_end_pos ) {
			return false;
		}

		// Make sure comment start belongs to this comment end.
		$comment_end2_pos = strpos( substr( $content, $comment_start_pos ), '*/' );

		if ( false !== $comment_end2_pos && ( $comment_start_pos + $comment_end2_pos ) < $comment_end_pos ) {
			return false;
		}

		// Allow for '/**' within doc comment.
		$subcontent         = substr( $content, 0, $comment_start_pos );
		$comment_start2_pos = strrpos( $subcontent, '/**' );

		while ( false !== $comment_start2_pos && false === strpos( $subcontent, '*/', $comment_start2_pos ) ) {
			$comment_start_pos  = $comment_start2_pos;
			$subcontent         = substr( $subcontent, 0, $comment_start_pos );
			$comment_start2_pos = strrpos( $subcontent, '/**' );
		}

		return substr( $content, $comment_start_pos, $comment_end_pos + 2 );
	}
}
