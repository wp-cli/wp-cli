<?php

namespace WP_CLI;

use cli\Colors;
use cli\Table;
use Mustangostang\Spyc;
use Iterator;
use Traversable;
use WP_CLI;

/**
 * Output one or more items in a given format (e.g. table, JSON).
 *
 * Supports built-in formats (table, json, csv, yaml, count, ids) and allows
 * extensions to register custom formats via Formatter::add_format().
 *
 * @phpstan-type FormatterArgs array{format?: string, fields?: string|array<string>, field?: string, alignments?: array<string, int>, ascii?: bool, ...}
 *
 * @property-read string             $format
 * @property-read string[]           $fields
 * @property-read string|null        $field
 * @property-read array<string, int> $alignments
 */
class Formatter {

	/**
	 * Maximum width for a table cell value.
	 *
	 * @deprecated 3.1.0 Truncation is now handled by `cli\table\Ascii::setMaxCellLines()` for interactive ASCII tables only.
	 *
	 * @var int
	 */
	const MAX_CELL_WIDTH = 2048;

	/**
	 * Maximum number of rendered lines per cell in interactive multi-item ASCII tables.
	 *
	 * Only applies to bordered ASCII tables on a TTY; piped tab-separated tables,
	 * single-item tables, CSV, JSON, YAML, and `--field` output are not truncated.
	 *
	 * @var int
	 */
	const MAX_CELL_LINES = 20;

	/**
	 * Custom format handlers registered by extensions.
	 *
	 * @var array<string, callable>
	 */
	private static $custom_formatters = [];

	/**
	 * Options for custom format handlers.
	 *
	 * @var array<string, array{single_item?: bool, streaming?: bool}>
	 */
	private static $format_options = [];

	/**
	 * Single-value format handlers for WP_CLI::print_value().
	 *
	 * @var array<string, callable>
	 */
	private static $single_value_formatters = [];

	/**
	 * Whether the built-in format handlers have been registered yet.
	 *
	 * @var bool
	 */
	private static $builtin_formats_registered = false;

	/**
	 * How the items should be output.
	 *
	 * @var array{format: string, fields: string[], field: string|null, alignments: array<string, int>}
	 */
	private $args;

	/**
	 * Standard prefix for object fields.
	 *
	 * @var string|false
	 */
	private $prefix;

	/**
	 * @param array<string, mixed> $assoc_args Output format arguments.
	 * @param-out array<string, mixed> $assoc_args
	 * @param array<string>|string|null $fields Fields to display of each item.
	 * @param string|false $prefix Check if fields have a standard prefix.
	 * False indicates empty prefix.
	 */
	public function __construct( &$assoc_args, $fields = null, $prefix = false ) {
		$format_args = [
			'format'     => 'table',
			'fields'     => $fields,
			'field'      => null,
			'alignments' => [],
		];

		foreach ( array_keys( $format_args ) as $key ) {
			if ( isset( $assoc_args[ $key ] ) ) {
				$format_args[ $key ] = $assoc_args[ $key ];
				unset( $assoc_args[ $key ] );
			}
		}

		if ( is_string( $format_args['fields'] ) ) {
			$format_args['fields'] = array_values(
				array_filter(
					array_map( 'trim', explode( ',', $format_args['fields'] ) ),
					static function ( $name ) {
						return '' !== $name;
					}
				)
			);
		} elseif ( ! is_array( $format_args['fields'] ) ) {
			$format_args['fields'] = [];
		}

		/** @var array<int, string> $fields_array */
		$fields_array          = is_array( $format_args['fields'] ) ? $format_args['fields'] : [];
		$format_args['fields'] = array_map(
			function ( $v ) {
				return (string) $v;
			},
			$fields_array
		);

		/** @var array{format: string, fields: array<string>, field: string|null, alignments: array<string, int>} $format_args */
		$this->args   = $format_args;
		$this->prefix = $prefix;

		self::register_builtin_formats();
	}

	/**
	 * Register a custom format handler.
	 *
	 * Allows extensions to add custom output formats. The handler receives an array
	 * of items (each item is an array of field => value pairs), an array of field
	 * names, the Formatter instance, and a key/value args array, and should output
	 * the formatted data directly.
	 *
	 * Built-in formats can be overridden by registering a handler with the same name.
	 *
	 * ## STREAMING
	 *
	 * A handler that writes each item on its own, without needing the whole set of
	 * items first, can be registered with the `streaming` option. When a command then
	 * passes its items as an iterator, the handler receives them as an iterable that
	 * yields the items one by one, so they don't all have to be held in memory, and
	 * `$args['streaming']` is true. Such a handler must loop over the items only once
	 * and must not use functions that need an array, like count() or reset(). When
	 * the items are an array, it receives an array as usual.
	 *
	 * The built-in `csv`, `json`, `table` and `yaml` formats are registered with `streaming`.
	 * A handler that overrides one of them without the option receives all items as an array.
	 * Tables are only written row by row when STDOUT is piped, as the bordered table shown
	 * on a terminal needs the width of every column first.
	 *
	 * ## EXAMPLE
	 *
	 *     // Register a custom XML format
	 *     WP_CLI\Formatter::add_format( 'xml', function( $items, $fields, $formatter, $args ) {
	 *         echo "<?xml version=\"1.0\"?>\n<items>\n";
	 *         foreach ( $items as $item ) {
	 *             echo "  <item>\n";
	 *             foreach ( $item as $key => $value ) {
	 *                 echo "    <{$key}>" . htmlspecialchars( $value ) . "</{$key}>\n";
	 *             }
	 *             echo "  </item>\n";
	 *         }
	 *         echo "</items>\n";
	 *     });
	 *
	 *     // Register a format that writes one JSON object per line, streaming the items
	 *     WP_CLI\Formatter::add_format( 'jsonl', function( $items, $fields, $formatter, $args ) {
	 *         foreach ( $items as $item ) {
	 *             echo json_encode( $item ) . "\n";
	 *         }
	 *     }, [ 'streaming' => true ] );
	 *
	 * @param string                                     $format_name Name of the format (e.g. 'xml', 'nagios').
	 * @param callable                                   $handler     Callback to handle formatting. Receives ($items, $fields, $formatter, $args) and should output directly.
	 * @param array{single_item?: bool, streaming?: bool} $options    Optional metadata/options. `single_item`: whether
	 *                                                                display_item() passes a single item. `streaming`: whether
	 *                                                                the handler accepts the items as an iterable (see above).
	 * @return void
	 */
	public static function add_format( $format_name, $handler, $options = [] ) {
		if ( ! is_callable( $handler ) ) {
			WP_CLI::error( 'Format handler must be callable.' );
		}

		// Make sure the built-ins are in place first, so that registering a
		// handler for an existing format name always overrides the built-in one.
		self::register_builtin_formats();

		self::$custom_formatters[ $format_name ] = $handler;
		self::$format_options[ $format_name ]    = $options;
	}



	/**
	 * Register a custom single-value format handler for WP_CLI::print_value().
	 *
	 * Allows extensions to add custom output formats for single values. The handler
	 * receives a single value and should return the formatted string (without trailing newline).
	 *
	 * Built-in single-value formats can be overridden by registering a handler with the same name.
	 *
	 * ## EXAMPLE
	 *
	 *     // Register a custom format for single values
	 *     WP_CLI\Formatter::add_single_value_format( 'plaintext', function( $value ) {
	 *         if ( is_array( $value ) || is_object( $value ) ) {
	 *             return var_export( $value, true );
	 *         }
	 *         return (string) $value;
	 *     });
	 *
	 * @param string   $format_name Name of the format (e.g. 'json', 'yaml', 'plaintext').
	 * @param callable $handler     Callback to handle formatting. Receives ($value) and should return formatted string.
	 * @return void
	 */
	public static function add_single_value_format( $format_name, $handler ) {
		if ( ! is_callable( $handler ) ) {
			WP_CLI::error( 'Single-value format handler must be callable.' );
		}

		// Make sure the built-ins are in place first, so that registering a
		// handler for an existing format name always overrides the built-in one.
		self::register_builtin_formats();

		self::$single_value_formatters[ $format_name ] = $handler;
	}

	/**
	 * Format a single value using registered formatters.
	 *
	 * Used by WP_CLI::print_value() to format single values.
	 *
	 * @param mixed  $value  The value to format.
	 * @param string $format The format to use (e.g. 'json', 'yaml', 'var_export').
	 * @return string The formatted value (without trailing newline).
	 */
	public static function format_single_value( $value, $format ) {
		self::register_builtin_formats();

		if ( isset( self::$single_value_formatters[ $format ] ) ) {
			return call_user_func( self::$single_value_formatters[ $format ], $value );
		}

		// Fallback to default behavior if format not registered
		if ( is_array( $value ) || is_object( $value ) ) {
			return var_export( $value, true );
		}

		// @phpstan-ignore cast.string
		return (string) $value;
	}

	/**
	 * Register built-in format handlers.
	 *
	 * This method registers the default format handlers (table, json, csv, yaml, count, ids)
	 * using the add_format() API, allowing them to be overridden like custom formats.
	 *
	 * It is called during bootstrap, but is also self-triggered from every entry
	 * point into the registry, so that the Formatter keeps working when it is used
	 * without the WP-CLI bootstrap having run for this particular copy of the class
	 * (as a Composer library, in unit tests, or when a second copy of WP-CLI on the
	 * autoloader stack wins the class lookup).
	 *
	 * Repeat calls are a no-op, so registering built-ins never clobbers a handler
	 * that an extension registered for the same format name.
	 *
	 * @return void
	 */
	public static function register_builtin_formats() {
		if ( self::$builtin_formats_registered ) {
			return;
		}

		// Set before registering, as add_format() calls back into this method.
		self::$builtin_formats_registered = true;

		// Register 'table' format
		self::add_format(
			'table',
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $args required for API consistency
			static function ( $items, $fields, $formatter = null, $args = [] ) {
				$ascii_pre_colorized = $args['ascii_pre_colorized'] ?? false;
				$single_item         = ! empty( $args['single_item'] );
				if ( $formatter instanceof Formatter ) {
					$formatter->show_table( $items, $fields, $ascii_pre_colorized, $single_item );
				} else {
					// Fallback if no formatter instance provided
					$table = new Table();
					if ( ! $single_item ) {
						$table->setMaxCellLines( self::MAX_CELL_LINES );
					}
					$table->setHeaders( $fields );
					foreach ( self::get_table_lines( $table, $items ) as $line ) {
						WP_CLI::line( $line );
					}
				}
			},
			[ 'streaming' => true ]
		);

		// Register 'json' format
		self::add_format(
			'json',
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $formatter required for API consistency
			static function ( $items, $fields, $formatter = null, $args = [] ) {
				if ( ! is_array( $items ) ) {
					// Streamed items: write them one by one.
					$flags     = defined( 'JSON_PARTIAL_OUTPUT_ON_ERROR' ) ? JSON_PARTIAL_OUTPUT_ON_ERROR : 0; // phpcs:ignore PHPCompatibility.Constants.NewConstants.json_partial_output_on_errorFound
					$separator = '';
					echo '[';
					foreach ( $items as $item ) {
						echo $separator, json_encode( $item, $flags );
						$separator = ',';
					}
					echo ']';
					return;
				}

				// For single-item display, output the item directly without array wrapper
				if ( ! empty( $args['single_item'] ) && count( $items ) === 1 ) {
					$item = reset( $items );
					if ( defined( 'JSON_PARTIAL_OUTPUT_ON_ERROR' ) ) {
						// phpcs:ignore PHPCompatibility.Constants.NewConstants.json_partial_output_on_errorFound
						echo json_encode( $item, JSON_PARTIAL_OUTPUT_ON_ERROR );
					} else {
						echo json_encode( $item );
					}
					echo "\n";
				} elseif ( defined( 'JSON_PARTIAL_OUTPUT_ON_ERROR' ) ) {
						// phpcs:ignore PHPCompatibility.Constants.NewConstants.json_partial_output_on_errorFound
						echo json_encode( $items, JSON_PARTIAL_OUTPUT_ON_ERROR );
				} else {
					echo json_encode( $items );
				}
			},
			[ 'streaming' => true ]
		);

		// Register 'csv' format
		self::add_format(
			'csv',
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $formatter, $args required for API consistency
			static function ( $items, $fields, $formatter = null, $args = [] ) {
				Utils\write_csv( STDOUT, $items, $fields );
			},
			[ 'streaming' => true ]
		);

		// Register 'yaml' format
		self::add_format(
			'yaml',
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $formatter required for API consistency
			static function ( $items, $fields, $formatter = null, $args = [] ) {
				if ( ! is_array( $items ) ) {
					// Streamed items: dump each one as a single-item list. Without the document
					// header that each dump starts with, this is the same as dumping all at once.
					$header = "---\n";
					echo $header;
					foreach ( $items as $item ) {
						echo substr( Spyc::YAMLDump( [ $item ], 2, 0 ), strlen( $header ) );
					}
					return;
				}

				// For single-item display, output the item directly without array wrapper
				if ( ! empty( $args['single_item'] ) && count( $items ) === 1 ) {
					/** @var array<mixed>|\stdClass $item */
					$item = reset( $items );
					echo Spyc::YAMLDump( $item, 2, 0 );
				} else {
					echo Spyc::YAMLDump( $items, 2, 0 );
				}
			},
			[ 'streaming' => true ]
		);

		// Register 'count' format
		self::add_format(
			'count',
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $fields, $formatter, $args required for API consistency
			static function ( $items, $fields, $formatter = null, $args = [] ) {
				echo count( $items );
			},
			[ 'single_item' => false ]
		);

		// Register 'ids' format
		self::add_format(
			'ids',
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $fields, $formatter, $args required for API consistency
			static function ( $items, $fields, $formatter = null, $args = [] ) {
				echo implode( ' ', $items );
			},
			[ 'single_item' => false ]
		);

		// Register single-value formats for WP_CLI::print_value()

		// Register 'json' single-value format
		self::add_single_value_format(
			'json',
			static function ( $value ) {
				return json_encode( $value );
			}
		);

		// Register 'yaml' single-value format
		self::add_single_value_format(
			'yaml',
			static function ( $value ) {
				/**
				 * @var array<mixed> $value
				 */
				return Spyc::YAMLDump( $value, 2, 0 );
			}
		);

		$var_export_handler = static function ( $value ) {
			if ( is_array( $value ) || is_object( $value ) ) {
				return var_export( $value, true );
			}
			return (string) $value;
		};

		// Register 'var_export' single-value format (default for arrays/objects)
		self::add_single_value_format( 'var_export', $var_export_handler );

		// Register 'plaintext' single-value format
		self::add_single_value_format( 'plaintext', $var_export_handler );
	}

	/**
	 * Get list of all available format names.
	 *
	 * Returns built-in formats plus any custom formats that have been registered.
	 * The list can be filtered via the 'formatter_available_formats' hook.
	 *
	 * ## EXAMPLE
	 *
	 *     // Get all available formats
	 *     $formats = WP_CLI\Formatter::get_available_formats();
	 *     // Returns: [ 'table', 'json', 'csv', 'yaml', 'count', 'ids', ... custom formats ]
	 *
	 *     // Filter to add a format to the list
	 *     WP_CLI::add_hook( 'formatter_available_formats', function( $formats ) {
	 *         $formats[] = 'my_custom_format';
	 *         return $formats;
	 *     });
	 *
	 * @return string[] Array of format names.
	 */
	public static function get_available_formats() {
		self::register_builtin_formats();

		$all_formats = array_keys( self::$custom_formatters );

		/**
		 * Filter the list of available output formats.
		 *
		 * @param string[] $formats Array of format names.
		 */
		return WP_CLI::do_hook( 'formatter_available_formats', $all_formats );
	}

	/**
	 * Magic getter for arguments.
	 *
	 * @param string $key
	 * @return mixed
	 */
	public function __get( $key ) {
		return $this->args[ $key ];
	}

	/**
	 * Display multiple items according to the output arguments.
	 *
	 * @param iterable<mixed>       $items The items to display.
	 * @param bool|array<int, bool> $ascii_pre_colorized Optional. A boolean or an array of booleans to pass to `format()` if items in the table are pre-colorized. Default false.
	 * @return void
	 */
	public function display_items( $items, $ascii_pre_colorized = false ) {
		if ( null !== $this->args['field'] && '' !== $this->args['field'] ) {
			$this->show_single_field( $items, $this->args['field'] );
		} else {
			if ( $items instanceof Iterator ) {
				$streamed = $this->stream_items( $items, $ascii_pre_colorized );
				if ( true === $streamed ) {
					return;
				}
				if ( is_array( $streamed ) ) {
					$items = $streamed;
				}
			}

			// Convert Traversable to array early to avoid consumption issues and enable validation.
			// The keys are not used for the output, so don't let repeated keys overwrite items.
			// Only keep the requested fields of each item, so that large items, like posts, don't
			// all have to be held in memory.
			if ( $items instanceof Traversable ) {
				$all             = [];
				$resolved_fields = [];
				foreach ( $items as $item ) {
					$all[] = $this->reduce_item( $item, $resolved_fields );
				}
				$items = $all;
			}

			// Check if this is a custom formatter or a built-in format that needs field validation
			// Skip validation for count/ids formats as they don't use fields
			$skip_field_validation  = in_array( $this->args['format'], [ 'count', 'ids' ], true );
			$is_custom_format       = isset( self::$custom_formatters[ $this->args['format'] ] );
			$needs_field_validation = ! $skip_field_validation && ( in_array( $this->args['format'], [ 'csv', 'json', 'table', 'yaml' ], true ) || $is_custom_format );

			if ( $needs_field_validation ) {
				// Validate fields exist in at least one item and resolve field names with prefix support
				if ( ! empty( $this->args['fields'] ) ) {
					$this->validate_fields( $items );
				}
			}

			$this->format( $items, $ascii_pre_colorized );
		}
	}

	/**
	 * Pass items from an iterator to a format handler one by one, without holding them all in memory.
	 *
	 * Only formats registered with the `streaming` option are streamed. The handler receives the
	 * same rows as when passing an array, prepared one at a time.
	 *
	 * Each item is read from the iterator only once, as reading an item can run callbacks,
	 * for example those of an `Iterators\Transform`.
	 *
	 * @param Iterator<mixed>       $items               Items.
	 * @param bool|array<int, bool> $ascii_pre_colorized Passed on to the handler.
	 * @return true|array<int, mixed>|false True if the items were streamed. If they cannot be
	 *                                      streamed, the items read from the iterator, or false
	 *                                      if it was not read.
	 */
	private function stream_items( Iterator $items, $ascii_pre_colorized = false ) {
		$format = $this->args['format'];

		if ( ! isset( self::$custom_formatters[ $format ] ) || empty( self::$format_options[ $format ]['streaming'] ) ) {
			return false;
		}

		$items->rewind();

		// Like in format(), these formats get the items as they are.
		$raw_items = in_array( $format, [ 'ids', 'count' ], true );

		$fields = $this->args['fields'];
		$first  = null;
		if ( $items->valid() ) {
			$first = $items->current();
		}

		$first_values = [];
		if ( $items->valid() && ! $raw_items && ! empty( $fields ) ) {
			// Resolve the fields like validate_fields() does. If any of them is missing from
			// the first item, fall back to the regular path, which checks the other items.
			if ( ! is_array( $first ) && ! is_object( $first ) ) {
				return $this->read_remaining_items( $items, $first );
			}

			foreach ( $fields as $i => $field ) {
				$has_value = false;
				$value     = null;
				$key       = $this->find_item_key( $first, $field, true, $has_value, $value );
				if ( null === $key ) {
					return $this->read_remaining_items( $items, $first, $first_values );
				}
				if ( $has_value ) {
					$first_values[ $key ] = $value;
				}
				$fields[ $i ] = $key;
			}
			$this->args['fields'] = $fields;
		}

		$args = [
			'ascii_pre_colorized' => $ascii_pre_colorized,
			'streaming'           => true,
		];
		call_user_func( self::$custom_formatters[ $format ], $this->generate_rows( $items, $first, $fields, $raw_items, $first_values ), $fields, $this, $args );

		return true;
	}

	/**
	 * Yield the rows to output for the items of an iterator.
	 *
	 * @param Iterator<mixed>      $items        Items, positioned at the first one.
	 * @param mixed                $first        The first item, already read from the iterator.
	 * @param string[]             $fields       Resolved field names.
	 * @param bool                 $raw_items    Whether to yield the items as they are.
	 * @param array<string, mixed> $first_values Optional. Values already resolved on $first.
	 * @return \Generator<int, mixed>
	 */
	private function generate_rows( Iterator $items, $first, $fields, $raw_items, array $first_values = [] ) {
		$item = $first;
		while ( $items->valid() ) {
			yield $raw_items ? $item : $this->prepare_row( $item, $fields, $first_values );
			$first_values = [];

			$items->next();
			if ( $items->valid() ) {
				$item = $items->current();
			}
		}
	}

	/**
	 * Prepare an item for output the same way as display_items() and format() do for an array of items.
	 *
	 * @param mixed                $item       Item.
	 * @param string[]             $fields     Resolved field names.
	 * @param array<string, mixed> $prefetched Optional. Already-resolved field values for $item.
	 * @return mixed
	 */
	private function prepare_row( $item, $fields, array $prefetched = [] ) {
		if ( ! is_array( $item ) && ! is_object( $item ) ) {
			return $item;
		}

		$is_tabular = in_array( $this->args['format'], [ 'table', 'csv' ], true );
		$row        = $this->extract_row_fields( $item, $fields, $prefetched );

		return $is_tabular ? self::prepare_tabular_row( $row ) : $row;
	}

	/**
	 * Extract selected fields from an array or object item into a row array.
	 *
	 * @param array<int|string, mixed>|object $item       Item.
	 * @param string[]                        $fields     Resolved field names.
	 * @param array<string, mixed>            $prefetched Optional. Already-resolved field values for $item.
	 * @return array<int|string, mixed>
	 */
	private function extract_row_fields( $item, $fields, array $prefetched = [] ) {
		if ( is_array( $item ) ) {
			return Utils\pick_fields( $item, $fields );
		}

		$row = [];
		foreach ( $fields as $field ) {
			if ( array_key_exists( $field, $prefetched ) ) {
				$row[ $field ] = $prefetched[ $field ];
			} elseif ( isset( $item->$field ) ) {
				$row[ $field ] = $item->$field;
			} else {
				$has_value = false;
				$value     = null;
				if ( $this->is_object_property_accessible( $item, $field, $has_value, $value ) ) {
					$row[ $field ] = $has_value ? $value : $item->$field;
				} else {
					$row[ $field ] = null;
				}
			}
		}

		return $row;
	}

	/**
	 * Convert complex/boolean values to strings for tabular (table/CSV) output in a single pass.
	 *
	 * @param array<int|string, mixed> $row Row.
	 * @return array<int|string, mixed>
	 */
	private static function prepare_tabular_row( $row ) {
		foreach ( $row as $key => $value ) {
			if ( is_array( $value ) || is_object( $value ) ) {
				$value = json_encode( $value );
			} elseif ( is_bool( $value ) ) {
				$value = $value ? 'true' : 'false';
			}

			$row[ $key ] = $value;
		}
		return $row;
	}

	/**
	 * Read the remaining items of an iterator whose current item was already read.
	 *
	 * Like display_items() does for other iterators, only the requested fields are kept.
	 *
	 * @param Iterator<mixed>      $items        Items.
	 * @param mixed                $current      The current item.
	 * @param array<string, mixed> $first_values Optional. Values already resolved on $current.
	 * @return array<int, mixed>
	 */
	private function read_remaining_items( Iterator $items, $current, array $first_values = [] ): array {
		$resolved_fields = [];
		$all             = [ $this->reduce_item( $current, $resolved_fields, $first_values ) ];
		$items->next();
		while ( $items->valid() ) {
			$all[] = $this->reduce_item( $items->current(), $resolved_fields );
			$items->next();
		}
		return $all;
	}

	/**
	 * Reduce an item from an iterator to the keys of the requested fields.
	 *
	 * Each field is resolved like validate_fields() does: by the first item that has it,
	 * preferring the key without the prefix. Later items only keep the resolved key, with
	 * its current value. Field resolution, the warnings about missing fields and the output
	 * are therefore the same as for the full items. Items are kept as they are for the `ids`
	 * and `count` formats, which use the whole items, and when no fields are requested.
	 *
	 * @param mixed                 $item            Item.
	 * @param array<string, string> $resolved_fields Keys of the fields resolved so far, updated
	 *                                               while reducing the items of an iterator.
	 * @param array<string, mixed>  $prefetched      Optional. Already-resolved field values for $item.
	 * @return mixed
	 */
	private function reduce_item( $item, array &$resolved_fields, array $prefetched = [] ) {
		if (
			empty( $this->args['fields'] )
			|| ( ! is_array( $item ) && ! is_object( $item ) )
			|| in_array( $this->args['format'], [ 'ids', 'count' ], true )
		) {
			return $item;
		}

		$reduced = [];
		foreach ( $this->args['fields'] as $field ) {
			$has_value = false;
			$value     = null;
			if ( isset( $resolved_fields[ $field ] ) ) {
				$key = $resolved_fields[ $field ];
				if ( array_key_exists( $key, $prefetched ) ) {
					$has_value = true;
					$value     = $prefetched[ $key ];
				} elseif ( ! $this->item_has_key( $item, $key, $has_value, $value ) ) {
					continue;
				}
			} elseif ( array_key_exists( $field, $prefetched ) ) {
				$key                       = $field;
				$has_value                 = true;
				$value                     = $prefetched[ $field ];
				$resolved_fields[ $field ] = $key;
			} elseif (
				false !== $this->prefix
				&& '' !== $this->prefix
				&& array_key_exists( $this->prefix . '_' . $field, $prefetched )
			) {
				if ( $this->item_has_key( $item, $field, $has_value, $value ) ) {
					$key = $field;
				} else {
					$key       = $this->prefix . '_' . $field;
					$has_value = true;
					$value     = $prefetched[ $key ];
				}
				$resolved_fields[ $field ] = $key;
			} else {
				$key = $this->find_item_key( $item, $field, true, $has_value, $value );
				if ( null === $key ) {
					continue;
				}
				$resolved_fields[ $field ] = $key;
			}

			$reduced[ $key ] = $has_value ? $value : ( is_object( $item ) ? $item->$key : $item[ $key ] );
		}

		return $reduced;
	}

	/**
	 * Display a single item according to the output arguments.
	 *
	 * @param mixed                    $item
	 * @param bool|array<int, bool>    $ascii_pre_colorized Optional. A boolean or an array of booleans to pass to `show_multiple_fields()` if the item in the table is pre-colorized. Default false.
	 * @return void
	 */
	public function display_item( $item, $ascii_pre_colorized = false ) {
		if ( isset( $this->args['field'] ) ) {
			$item      = (object) $item;
			$has_value = false;
			$value     = null;
			$key       = $this->find_item_key( $item, $this->args['field'], true, $has_value, $value );
			if ( null === $key ) {
				WP_CLI::warning( "Field not found in item: {$this->args['field']}." );
				$value = null;
			} elseif ( ! $has_value ) {
				$value = $item->$key;
			}
			if ( in_array( $this->args['format'], [ 'table', 'csv' ], true ) && ( is_object( $value ) || is_array( $value ) ) ) {
				$value = json_encode( $value );
			}
			WP_CLI::print_value(
				$value,
				[
					'format' => $this->args['format'],
				]
			);
		} else {
			/**
			 * @var array<string, mixed> $item
			 */
			$this->show_multiple_fields( $item, $this->args['format'], $ascii_pre_colorized );
		}
	}

	/**
	 * Format items according to arguments.
	 *
	 * @param iterable<mixed>       $items Items.
	 * @param bool|array<int, bool> $ascii_pre_colorized Optional. A boolean or an array of booleans to pass to `show_table()` if items in the table are pre-colorized. Default false.
	 */
	private function format( $items, $ascii_pre_colorized = false ): void {
		$fields = $this->args['fields'];

		// Convert iterator to array if needed
		if ( ! is_array( $items ) ) {
			$items = iterator_to_array( $items, false );
		}

		// Check if a formatter is registered for this format
		if ( isset( self::$custom_formatters[ $this->args['format'] ] ) ) {
			// Special handling for 'ids' and 'count' formats - they work with raw items
			if ( in_array( $this->args['format'], [ 'ids', 'count' ], true ) ) {
				call_user_func( self::$custom_formatters[ $this->args['format'] ], $items, $fields, $this, [] );
				return;
			}

			$is_tabular = in_array( $this->args['format'], [ 'table', 'csv' ], true );

			// Filter columns and prepare tabular values in a single pass
			$formatted_items = [];
			foreach ( $items as $item ) {
				if ( is_array( $item ) || is_object( $item ) ) {
					$row               = $this->extract_row_fields( $item, $fields );
					$formatted_items[] = $is_tabular ? self::prepare_tabular_row( $row ) : $row;
				} else {
					$formatted_items[] = $item;
				}
			}

			$args    = [ 'ascii_pre_colorized' => $ascii_pre_colorized ];
			$handler = self::$custom_formatters[ $this->args['format'] ];
			call_user_func( $handler, $formatted_items, $fields, $this, $args );
			return;
		}

		// If no formatter is registered, show error
		WP_CLI::error( 'Invalid format: ' . $this->args['format'] );
	}

	/**
	 * Show a single field from a list of items.
	 *
	 * @param iterable<mixed> $items An iterable of items to show fields from.
	 * @param string          $field The field to show
	 */
	private function show_single_field( $items, $field ): void {
		$key         = null;
		$values      = [];
		$field_found = false;
		$item_count  = 0;

		foreach ( $items as $item ) {
			++$item_count;
			$item = (object) $item;

			// Resolve the key on first item that has the field
			if ( ! $field_found && null === $key ) {
				$key = $this->find_item_key( $item, $field, true );
				if ( null !== $key ) {
					$field_found = true;
				}
			}

			// Get value if key exists
			$value = ( null !== $key && isset( $item->$key ) ) ? $item->$key : null;

			if ( 'json' === $this->args['format'] ) {
				$values[] = $value;
			} else {
				WP_CLI::print_value(
					$value,
					[
						'format' => $this->args['format'],
					]
				);
			}
		}

		if ( ! $field_found && $item_count > 0 ) {
			WP_CLI::warning( "Field not found in any item: $field." );
		}

		if ( 'json' === $this->args['format'] ) {
			echo json_encode( $values );
		}
	}

	/**
	 * Validate that requested fields exist in at least one item.
	 * Warns if a field doesn't exist in any item.
	 * Also resolves field names to their actual keys (including prefixes).
	 *
	 * @param iterable<mixed> $items Items to validate
	 */
	private function validate_fields( $items ): void {
		// Track which fields have been found and their resolved keys
		$fields_to_find  = array_flip( $this->args['fields'] );
		$resolved_fields = [];
		$fields_count    = count( $fields_to_find );
		$found_count     = 0;
		$item_count      = 0;

		// Iterate through items once and check all fields
		foreach ( $items as $item ) {
			++$item_count;
			// Check each field that hasn't been found yet
			foreach ( $fields_to_find as $field => $_ ) {
				$key = $this->find_item_key( $item, $field, true );
				if ( null !== $key ) {
					// Store the resolved field name
					$resolved_fields[ $field ] = $key;
					// Mark this field as found
					unset( $fields_to_find[ $field ] );
					++$found_count;
					// If all fields found, we can stop early
					if ( $found_count === $fields_count ) {
						break 2;
					}
				}
			}
		}

		// Update the fields array with resolved field names
		foreach ( $this->args['fields'] as &$field ) {
			if ( isset( $resolved_fields[ $field ] ) ) {
				$field = $resolved_fields[ $field ];
			}
		}
		unset( $field ); // Break the reference to avoid issues with subsequent foreach loops

		// Only warn about missing fields if there were items to check
		if ( $item_count > 0 ) {
			// Warn about any fields that weren't found in any item
			foreach ( $fields_to_find as $missing_field => $_ ) {
				WP_CLI::warning( "Field not found in any item: $missing_field." );
			}
		}
	}

	/**
	 * Check if an object property is accessible.
	 *
	 * @param object $item
	 * @param string $key
	 * @param bool   $has_value Optional. Set to true if the value was resolved during the check.
	 * @param mixed  $value     Optional. Populated with the resolved value when $has_value is true.
	 * @return bool
	 */
	private function is_object_property_accessible( $item, $key, &$has_value = false, &$value = null ): bool {
		if ( ! is_object( $item ) ) {
			return false;
		}

		if ( isset( $item->$key ) ) {
			return true;
		}

		if ( property_exists( $item, $key ) ) {
			if ( \stdClass::class === get_class( $item ) ) {
				return true;
			}

			$property = new \ReflectionProperty( $item, $key );
			if ( ! $property->isPublic() ) {
				return false;
			}

			if ( PHP_VERSION_ID >= 70400 && $property->hasType() ) {
				if ( $property->isInitialized( $item ) ) {
					return true;
				}

				if ( ! method_exists( $item, '__get' ) ) {
					return false;
				}

				try {
					// Explicitly unset typed properties delegate to __get(), whereas never-initialized ones throw Error.
					$value     = $item->$key;
					$has_value = true;
					return true;
				} catch ( \Error $e ) {
					if (
						\Error::class === get_class( $e )
						&& __FILE__ === $e->getFile()
						&& false !== strpos( $e->getMessage(), 'must not be accessed before initialization' )
					) {
						return false;
					}

					throw $e;
				}
			}

			return true;
		}

		return false;
	}

	/**
	 * Check if an item has a key, as an accessible object property or an array key.
	 *
	 * @param mixed  $item
	 * @param string $key
	 * @param bool   $has_value Optional. Set to true if the value was resolved during the check.
	 * @param mixed  $value     Optional. Populated with the resolved value when $has_value is true.
	 * @return bool
	 */
	private function item_has_key( $item, $key, &$has_value = false, &$value = null ): bool {
		return ( is_object( $item ) && $this->is_object_property_accessible( $item, $key, $has_value, $value ) )
			|| ( is_array( $item ) && array_key_exists( $key, $item ) );
	}

	/**
	 * Find an object's key.
	 * If $prefix is set, a key with that prefix will be checked as fallback.
	 *
	 * @param mixed  $item
	 * @param string $field
	 * @param bool   $lenient   If true, return null instead of erroring when field is not found.
	 * @param bool   $has_value Optional. Set to true if the value was resolved during the check.
	 * @param mixed  $value     Optional. Populated with the resolved value when $has_value is true.
	 * @return string|null
	 */
	private function find_item_key( $item, $field, $lenient = false, &$has_value = false, &$value = null ) {
		$candidates = ( false !== $this->prefix && '' !== $this->prefix )
			? [ $field, $this->prefix . '_' . $field ]
			: [ $field ];

		foreach ( $candidates as $maybe_key ) {
			if ( $this->item_has_key( $item, $maybe_key, $has_value, $value ) ) {
				$key = $maybe_key;
				break;
			}
		}

		if ( ! isset( $key ) ) {
			if ( $lenient ) {
				return null;
			}
			WP_CLI::error( "Invalid field: $field." );
		}

		return $key;
	}

	/**
	 * Show multiple fields of an object.
	 *
	 * @param array<string, mixed>|object $data Data to display
	 * @param string                      $format Format to display the data in
	 * @param bool|array<int, bool>       $ascii_pre_colorized Optional. A boolean or an array of booleans to pass to `show_table()` if the item in the table is pre-colorized. Default false.
	 */
	private function show_multiple_fields( $data, $format, $ascii_pre_colorized = false ): void {

		$ordered_data = [];
		foreach ( $this->args['fields'] as $field ) {
			$has_value = false;
			$value     = null;
			$key       = $this->find_item_key( $data, $field, true, $has_value, $value );
			if ( null === $key ) {
				// Field doesn't exist, show warning
				WP_CLI::warning( "Field not found in item: $field." );
			} else {
				$ordered_data[ $key ] = $has_value ? $value : ( is_object( $data ) ? $data->$key : $data[ $key ] );
			}
		}

		// Check if a formatter is registered for this format
		if ( isset( self::$custom_formatters[ $format ] ) ) {
			// Verify the format supports single-item display
			$options = self::$format_options[ $format ] ?? [];
			if ( isset( $options['single_item'] ) && ! $options['single_item'] ) {
				WP_CLI::error( 'Invalid format: ' . $format );
			}

			// For table and csv formats in single-item display, convert to rows format
			if ( in_array( $format, [ 'table', 'csv' ], true ) ) {
				$rows   = $this->assoc_array_to_rows( $ordered_data );
				$fields = [ 'Field', 'Value' ];
				$args   = [
					'single_item'         => true,
					'ascii_pre_colorized' => $ascii_pre_colorized,
				];
				call_user_func( self::$custom_formatters[ $format ], $rows, $fields, $this, $args );
			} else {
				$args = [ 'single_item' => true ];
				call_user_func( self::$custom_formatters[ $format ], [ $ordered_data ], array_keys( $ordered_data ), $this, $args );
			}
			return;
		}

		// If no formatter is registered, show error
		WP_CLI::error( 'Invalid format: ' . $format );
	}

	/**
	 * Show items in a \cli\Table.
	 *
	 * @param iterable<int, array<string, mixed>|object> $items Items.
	 * @param array<int, string>                         $fields Fields.
	 * @param bool|array<int, bool>                      $ascii_pre_colorized Optional. A boolean or an array of booleans to pass to `Table::setAsciiPreColorized()` if items in the table are pre-colorized. Default false.
	 * @param bool                                       $single_item Optional. Whether displaying a single item. Default false.
	 * @return void
	 */
	private function show_table( $items, $fields, $ascii_pre_colorized = false, $single_item = false ) {
		$table = new Table();

		$enabled = WP_CLI::get_runner()->in_color();
		if ( $enabled ) {
			Colors::disable( true );
		}

		try {
			$table->setAsciiPreColorized( $ascii_pre_colorized );
			if ( ! $single_item ) {
				$table->setMaxCellLines( self::MAX_CELL_LINES );
			}
			$table->setHeaders( $fields );
			$table->setAlignments(
				$this->args['alignments']
			);

			// Items from an iterator are read while the lines are written, which can throw.
			foreach ( self::get_table_lines( $table, $items ) as $line ) {
				WP_CLI::line( $line );
			}
		} finally {
			if ( $enabled ) {
				Colors::enable( true );
			}
		}
	}

	/**
	 * Get the lines of a table with the given items as rows.
	 *
	 * If the table can render each row as it is read, which is the case when STDOUT is piped,
	 * the items are not all held in memory.
	 *
	 * @param Table                                        $table Table with the headers set.
	 * @param iterable<int, array<string, mixed>|object|mixed> $items Items.
	 * @return iterable<int, string>
	 */
	private static function get_table_lines( Table $table, iterable $items ) {
		$rows = ( static function () use ( $items ) {
			foreach ( $items as $item ) {
				/** @var array<int, string> $row */
				$row = array_values( (array) $item );
				yield $row;
			}
		} )();

		return $table->getDisplayLinesFromRows( $rows );
	}

	/**
	 * Format an associative array as a table.
	 *
	 * @param array<string, mixed> $fields Fields and values to format
	 * @return array<int, \stdClass>
	 */
	private function assoc_array_to_rows( $fields ) {
		$rows = [];

		foreach ( $fields as $field => $value ) {

			if ( ! is_string( $value ) ) {
				$value = json_encode( $value );
			}

			$rows[] = (object) [
				'Field' => $field,
				'Value' => $value,
			];
		}

		return $rows;
	}

	/**
	 * Transforms item values for string-based output formats (table/CSV).
	 *
	 * Converts complex types to strings:
	 * - Objects and arrays are converted to JSON strings
	 * - Booleans are converted to "true" or "false"
	 *
	 * @param mixed $item
	 * @return mixed
	 */
	public function transform_item_values_to_json( $item ) {
		if ( ! is_object( $item ) && ! is_array( $item ) ) {
			return $item;
		}

		foreach ( $this->args['fields'] as $field ) {
			$has_value  = false;
			$value      = null;
			$true_field = $this->find_item_key( $item, $field, true, $has_value, $value );
			if ( null === $true_field ) {
				// Field doesn't exist in this item, skip it
				continue;
			}
			if ( ! $has_value ) {
				$value = is_object( $item ) ? $item->$true_field : $item[ $true_field ];
			}
			if ( is_array( $value ) || is_object( $value ) ) {
				if ( is_object( $item ) ) {
					$item->$true_field = json_encode( $value );
				} else {
					$item[ $true_field ] = json_encode( $value );
				}
			} elseif ( is_bool( $value ) ) {
				// Convert boolean to string representation for table/CSV display
				if ( is_object( $item ) ) {
					$item->$true_field = $value ? 'true' : 'false';
				} else {
					$item[ $true_field ] = $value ? 'true' : 'false';
				}
			}
		}
		return $item;
	}
}
