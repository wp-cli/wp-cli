<?php

namespace WP_CLI\Dispatcher;

use Composer\Autoload\ClassLoader;
use WP_CLI;
use WP_CLI\DocParser;

/**
 * Placeholder for a command registered via a class name, materialized on first use.
 *
 * Registering a command eagerly means autoloading its class and parsing the doc
 * comments of all its methods, even if a different command ends up being run.
 * A lazy command only records the class names registered for its name, plus any
 * subcommands attached to it in the meantime, and builds the real command tree
 * once it is looked up.
 *
 * @package WP_CLI
 */
class LazyCommand extends CompositeCommand {

	/**
	 * Class names registered for this command, in registration order.
	 *
	 * @var array<int, class-string>
	 */
	private $classes = [];

	/**
	 * Autoloaders that located each class when it was registered, keyed like `$classes`.
	 *
	 * @var array<int, ClassLoader>
	 */
	private $class_loaders = [];

	/**
	 * Whether each registered class is bundled with WP-CLI, keyed like `$classes`.
	 *
	 * @var array<int, bool>
	 */
	private $bundled_classes = [];

	/**
	 * @param RootCommand|CompositeCommand $parent_command Parent command.
	 * @param string                       $name           Command name.
	 * @param class-string                 $class_name     Command class.
	 * @param ClassLoader|null             $class_loader   Autoloader that located the class when it was registered.
	 * @param bool                         $is_bundled     Whether the command is bundled with WP-CLI.
	 */
	public function __construct( $parent_command, $name, $class_name, $class_loader = null, $is_bundled = false ) {
		parent::__construct( $parent_command, $name, new DocParser( '' ) );

		$this->add_class( $class_name, $class_loader, $is_bundled );
	}

	/**
	 * Register another class for the same command name.
	 *
	 * @param class-string     $class_name   Command class.
	 * @param ClassLoader|null $class_loader Autoloader that located the class when it was registered.
	 * @param bool             $is_bundled   Whether the command is bundled with WP-CLI.
	 * @return void
	 */
	public function add_class( $class_name, $class_loader = null, $is_bundled = false ) {
		$index                           = count( $this->classes );
		$this->classes[]                 = $class_name;
		$this->bundled_classes[ $index ] = (bool) $is_bundled;
		if ( 0 === $index ) {
			$this->is_bundled = (bool) $is_bundled;
		}

		if ( null !== $class_loader ) {
			$this->class_loaders[ $index ] = $class_loader;
		}
	}

	/**
	 * Check whether the effective command represented by this lazy placeholder is bundled.
	 *
	 * Matches the namespace precedence applied during `materialize()`: a later
	 * `CommandNamespace` registration is ignored when an earlier class is present,
	 * so its provenance does not override the effective command's bundled flag.
	 *
	 * @return bool
	 */
	public function is_bundled() {
		$count = count( $this->classes );
		if ( $count <= 1 ) {
			return $this->is_bundled;
		}

		// Fast path: if all registered classes share the same provenance, no class loading is needed.
		$first = $this->bundled_classes[0];
		$mixed = false;
		for ( $i = 1; $i < $count; $i++ ) {
			if ( $this->bundled_classes[ $i ] !== $first ) {
				$mixed = true;
				break;
			}
		}

		if ( ! $mixed ) {
			return $first;
		}

		$effective_bundled = $first;
		foreach ( $this->classes as $index => $class_name ) {
			if ( isset( $this->class_loaders[ $index ] ) && ! class_exists( $class_name, false ) ) {
				$this->load_class_with_loader( $this->class_loaders[ $index ], $class_name );
			}

			if ( $index > 0 && class_exists( $class_name ) && is_subclass_of( $class_name, CommandNamespace::class ) ) {
				continue;
			}

			$effective_bundled = $this->bundled_classes[ $index ];
		}

		return $effective_bundled;
	}

	/**
	 * Build the real command, replicating the merge rules of `WP_CLI::add_command()`.
	 *
	 * @return Subcommand|CompositeCommand
	 */
	public function materialize() {
		/** @var RootCommand|CompositeCommand $parent */
		$parent  = $this->parent;
		$current = null;

		foreach ( $this->classes as $index => $class_name ) {
			// Load the class from where an eager registration would have, so
			// that an autoloader registered in the meantime cannot provide a
			// different definition of it or its parent classes.
			if ( isset( $this->class_loaders[ $index ] ) && ! class_exists( $class_name, false ) ) {
				$this->load_class_with_loader( $this->class_loaders[ $index ], $class_name );
			}

			if ( ! class_exists( $class_name ) ) {
				WP_CLI::error( sprintf( 'Callable %s does not exist, and cannot be registered as `wp %s`.', (string) json_encode( $class_name ), implode( ' ', array_slice( get_path( $this ), 1 ) ) ) );
			}

			$is_bundled = ! empty( $this->bundled_classes[ $index ] );
			$command    = CommandFactory::create( $this->name, $class_name, $parent, $is_bundled );

			$command_type = $command instanceof CommandNamespace ? 'namespace' : 'command';
			WP_CLI::debug( "Adding {$command_type}: {$this->name} ({$class_name}, lazily)", 'commands' );

			if ( null !== $current && $command instanceof CommandNamespace ) {
				continue;
			}

			if ( $current instanceof CompositeCommand && $current->can_have_subcommands() ) {
				$keep = ( $command instanceof CommandNamespace || ! $command->can_have_subcommands() ) ? $current : $command;
				foreach ( $current->get_subcommands() as $subname => $subcommand ) {
					$keep->add_subcommand( $subname, $subcommand, false );
				}
				foreach ( $command->get_subcommands() as $subname => $subcommand ) {
					$keep->add_subcommand( $subname, $subcommand, true );
				}
			}

			$current = $command;
		}

		/** @var Subcommand|CompositeCommand $current */

		if ( ! empty( $this->subcommands ) ) {
			if ( ! $current->can_have_subcommands() ) {
				throw new \Exception(
					sprintf( "'%s' can't have subcommands.", implode( ' ', get_path( $current ) ) )
				);
			}

			foreach ( $this->subcommands as $subname => $subcommand ) {
				$subcommand->parent = $current;
				$current->add_subcommand( $subname, $subcommand );
			}
		}

		return $current;
	}

	/**
	 * Load a class via its pinned Composer ClassLoader.
	 *
	 * If a competing autoloader ahead of the pinned loader also maps this class
	 * (for example, a Phar autoloader prepended after `--require` registered a
	 * project's copy of a bundled command), temporarily promote the pinned
	 * loader ahead of competing Composer autoloaders so parent classes,
	 * interfaces, and traits resolve from the same loader.
	 *
	 * When no earlier Composer autoloader maps the class (such as a community
	 * package command extending a bundled base class, even if an unrelated
	 * non-Composer plugin/theme autoloader is prepended), the loader is not
	 * promoted so bundled parent classes continue to resolve from WP-CLI.
	 *
	 * WP-CLI framework autoloaders always remain first so stale copies of
	 * `wp-cli/wp-cli` inside a project vendor directory cannot shadow them.
	 *
	 * @param ClassLoader $loader     Composer ClassLoader that located the class.
	 * @param string      $class_name Class name to load.
	 * @return void
	 */
	private function load_class_with_loader( ClassLoader $loader, $class_name ) {
		$normalized_class  = ltrim( $class_name, '\\' );
		$saved_autoloaders = spl_autoload_functions() ?: [];
		/**
		 * @var callable(string): void $loader_callback
		 */
		$loader_callback = [ $loader, 'loadClass' ];

		$is_shadowed = false;
		foreach ( $saved_autoloaders as $autoloader ) {
			if ( $autoloader === $loader_callback ) {
				break;
			}

			if ( is_array( $autoloader ) && $autoloader[0] instanceof ClassLoader && $autoloader[0]->findFile( $normalized_class ) ) {
				$is_shadowed = true;
				break;
			}
		}

		if ( ! $is_shadowed ) {
			$loader->loadClass( $normalized_class );
			return;
		}

		$framework_autoloaders = [];
		foreach ( $saved_autoloaders as $autoloader ) {
			if ( is_array( $autoloader ) && $autoloader[0] instanceof \WP_CLI\Autoloader ) {
				$framework_autoloaders[] = $autoloader[0];
			}
		}

		$was_registered = in_array( $loader_callback, $saved_autoloaders, true );
		if ( $was_registered ) {
			spl_autoload_unregister( $loader_callback );
		}
		spl_autoload_register( $loader_callback, true, true );

		foreach ( array_reverse( $framework_autoloaders ) as $framework_autoloader ) {
			$framework_autoloader->unregister();
			$framework_autoloader->register( true );
		}

		try {
			$loader->loadClass( $normalized_class );
		} finally {
			$current_autoloaders = spl_autoload_functions() ?: [];
			$prepended_during    = [];
			$appended_during     = [];
			$seen_known          = false;

			foreach ( $current_autoloaders as $autoloader ) {
				$is_known = $autoloader === $loader_callback || in_array( $autoloader, $saved_autoloaders, true );
				if ( $is_known ) {
					$seen_known = true;
					continue;
				}

				if ( $seen_known ) {
					$appended_during[] = $autoloader;
				} else {
					$prepended_during[] = $autoloader;
				}
			}

			foreach ( $current_autoloaders as $autoloader ) {
				spl_autoload_unregister( $autoloader );
			}

			foreach ( $prepended_during as $autoloader ) {
				spl_autoload_register( $autoloader, true, false );
			}

			foreach ( $saved_autoloaders as $autoloader ) {
				if ( in_array( $autoloader, $current_autoloaders, true ) ) {
					spl_autoload_register( $autoloader, true, false );
				}
			}

			foreach ( $appended_during as $autoloader ) {
				spl_autoload_register( $autoloader, true, false );
			}
		}
	}
}
