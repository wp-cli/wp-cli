<?php

use cli\Shell;
use WP_CLI\Dispatcher;
use WP_CLI\DocParser;
use WP_CLI\Loggers\Execution;
use WP_CLI\Process;
use WP_CLI\SynopsisParser;
use WP_CLI\Utils;

class Help_Command extends WP_CLI_Command {

	/**
	 * Gets help on WP-CLI, or on a specific command.
	 *
	 * ## OPTIONS
	 *
	 * [<command>...]
	 * : Get help on a specific command.
	 *
	 * [--full]
	 * : Show the full help, including help for all subcommands.
	 *
	 * ## EXAMPLES
	 *
	 *     # get help for `core` command
	 *     wp help core
	 *
	 *     # get help for `core download` subcommand
	 *     wp help core download
	 *
	 *     # get full help for `core`, including all subcommands
	 *     wp help core --full
	 *
	 * @param string[]             $args
	 * @param array<string, mixed> $assoc_args
	 * @return void
	 */
	public function __invoke( $args, $assoc_args ) {
		$r = WP_CLI::get_runner()->find_command_to_run( $args, WP_CLI::get_runner()->get_autocorrect_mode() );

		if ( is_array( $r ) ) {
			list( $command ) = $r;

			if ( ! empty( $assoc_args['full'] ) ) {
				$out = self::get_help_full( $command );
				self::pass_through_pager( $out );
			} else {
				self::show_help( $command );
			}
			WP_CLI::halt( 0 );
		}
	}

	/**
	 * @param Dispatcher\CompositeCommand|Dispatcher\Subcommand $command
	 * @return void
	 */
	private static function show_help( $command ) {
		self::pass_through_pager( self::get_help_as_string( $command ) );
	}

	/**
	 * @param array<int, string> $matches
	 * @return string
	 */
	private static function rewrap_param_desc( $matches ) {
		$param = $matches[1];
		$desc  = self::indent( "\t\t", $matches[2] );
		return "\t$param\n$desc\n\n";
	}

	/**
	 * @param string $whitespace
	 * @param string $text
	 * @return string
	 */
	private static function indent( $whitespace, $text ) {
		$lines = explode( "\n", $text );
		foreach ( $lines as &$line ) {
			$line = $whitespace . $line;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Locate an executable binary or command by name using a platform-appropriate detector.
	 *
	 * On Windows, this uses `where`, and on POSIX systems it uses `command -v`.
	 * This may not work accurately in PowerShell.
	 *
	 * @param string $binary Name of the binary or command to be found.
	 * @return bool True if this command has determined that the binary or other command exists, false otherwise.
	 */
	public static function binary_exists( $binary ) {
		if ( Utils\is_windows() ) {
			// This may not work in PowerShell; see https://stackoverflow.com/a/304447
			// If this needs to be adjusted to use 'where.exe' for PowerShell,
			// then we will need to add a way of detecting whether wp-cli is running in PowerShell.
			$detector = 'where';
		} else {
			// POSIX method to detect whether a command exists
			// This sometimes detects aliases.
			$detector = 'command -v';
		}

		$result = Process::create( $detector . ' ' . escapeshellarg( $binary ), null, null )->run();

		if ( 0 !== $result->return_code ) {
			// We could not reliably determine that the binary exists
			return false;
		} else {
			// POSIX binaries: command -v will return the path and exit 0
			// aliases: command -v may return the alias command and exit 0
			return true;
		}
	}

	/**
	 * Determine whether to use `less` or `more` as a pager
	 *
	 * This caches the determined pager.
	 *
	 * @return string The command to use for the pager. Defaults to `more`.
	 */
	public static function locate_pager() {
		static $pager = null;

		if ( empty( $pager ) ) {
			if ( self::binary_exists( 'less' ) ) {
				// less is not available in all systems
				$pager = 'less -R';
			} else {
				// more is part of the POSIX definition, and is also available on Windows.
				$pager = 'more';
			}
		}

		return $pager;
	}

	/**
	 * Pass a given set of output through the system's terminal pager.
	 *
	 * @param string $out The output to be run through the pager.
	 * @return mixed Termination status of the pager as reported by https://www.php.net/manual/en/function.proc-close.php
	 */
	private static function pass_through_pager( $out ) {

		// Bypass the pager when capturing output in-process, as it writes directly to STDOUT.
		if ( WP_CLI::get_logger() instanceof Execution ) {
			WP_CLI::log( $out );
			return 0;
		}

		if ( ! Utils\check_proc_available( null /*context*/, true /*return*/ ) ) {
			WP_CLI::line( $out );
			WP_CLI::debug( 'Warning: check_proc_available() failed in pass_through_pager().', 'help' );
			return -1;
		}

		$pager = getenv( 'PAGER' );
		// if '' we should assume that the user has explicitly disabled the pager by setting `PAGER=`
		if ( '' === $pager ) {
			WP_CLI::line( $out );
			return 0;
		}
		if ( false === $pager ) {
			$pager = self::locate_pager();
		}

		// If pager doesn't support ANSI colors, strip them from output.
		// Common pagers that don't support colors: more, pg, cat, and less without -R.
		// Pagers with color support typically use -R flag (less -R, most -R).
		if ( ! preg_match( '/(-R|--RAW-CONTROL-CHARS|--raw-control-chars)/i', $pager )
			&& preg_match( '/(^|[\s\/\\\\])(less|more|pg|cat)(\s|$)/i', $pager ) ) {
			$out = \cli\Colors::decolorize( $out );
			WP_CLI::debug( 'Stripping ANSI color codes for pager without color support: ' . $pager, 'help' );
		}

		// For Windows 7 need to set code page to something other than Unicode (65001) to get around "Not enough memory." error with `more.com` on PHP 7.1+.
		if ( 'more' === $pager && defined( 'PHP_WINDOWS_VERSION_MAJOR' ) && PHP_WINDOWS_VERSION_MAJOR < 10 ) {
			// Note will also apply to Windows 8 (see https://msdn.microsoft.com/en-us/library/windows/desktop/ms724832.aspx) but probably harmless anyway.
			$cp = (int) Utils\get_env_or_config( 'WP_CLI_WINDOWS_CODE_PAGE' ) ?: 1252; // Code page 1252 is the most used so probably the most compat.
			sapi_windows_cp_set( $cp );
		}

		// Convert string to file handle.
		$fd = fopen( 'php://temp', 'r+b' );
		if ( $fd ) {
			fwrite( $fd, $out );
			rewind( $fd );
		}

		/**
		 * @var array<resource> $descriptorspec
		 */
		$descriptorspec = [
			0 => $fd,
			1 => STDOUT,
			2 => STDERR,
		];

		$process = Utils\proc_open_compat( $pager, $descriptorspec, $pipes );
		return $process ? proc_close( $process ) : -1;
	}

	/**
	 * @param Dispatcher\CompositeCommand|Dispatcher\Subcommand $command
	 * @param string|null                                        $longdesc_with_links
	 * @return string
	 */
	private static function get_initial_markdown( $command, $longdesc_with_links = null ) {
		$name = implode( ' ', Dispatcher\get_path( $command ) );

		$binding = [
			'name'      => $name,
			'shortdesc' => $command->get_shortdesc(),
		];

		$binding['synopsis'] = "$name " . $command->get_synopsis();

		$alias = $command->get_alias();
		if ( $alias ) {
			$binding['alias'] = $alias;
		}
		$hook_name        = $command->get_hook();
		$hook_description = $hook_name ? Utils\get_hook_description( $hook_name ) : null;
		if ( $hook_description && 'after_wp_load' !== $hook_name ) {
			if ( $command->can_have_subcommands() ) {
				$binding['shortdesc'] .= "\n\nUnless overridden, these commands run on the '$hook_name' hook, $hook_description";
			} else {
				$binding['shortdesc'] .= "\n\nThis command runs on the '$hook_name' hook, $hook_description";
			}
		}
		$deprecation_message = self::get_command_deprecation_message( $command );
		if ( null !== $deprecation_message ) {
			$binding['shortdesc'] .= "\n\nDeprecated" . ( '' !== $deprecation_message ? ': ' . $deprecation_message : '.' );
		}

		// Add description paragraphs from longdesc to shortdesc for DESCRIPTION section
		if ( null === $longdesc_with_links ) {
			$longdesc_with_links = self::parse_reference_links( $command->get_longdesc() );
		}
		$longdesc_description = self::get_longdesc_description( $longdesc_with_links );
		if ( $longdesc_description ) {
			$binding['shortdesc'] .= "\n\n" . $longdesc_description;
		}

		if ( $command->can_have_subcommands() ) {
			$binding['has-subcommands']['subcommands'] = self::render_subcommands( $command );
		}

		$binding['root_command'] = $command instanceof WP_CLI\Dispatcher\RootCommand;

		return Utils\mustache_render( 'man.mustache', $binding );
	}

	/**
	 * @param Dispatcher\CompositeCommand $command
	 * @return array<int, string>
	 */
	private static function render_subcommands( $command ) {
		$subcommands = [];
		foreach ( $command->get_subcommands() as $subcommand ) {
			$disabled_reason = WP_CLI::get_runner()->get_command_disabled_reason( $subcommand );

			$subcommands[ $subcommand->get_name() ] = [
				'desc'            => $subcommand->get_shortdesc(),
				'disabled_reason' => $disabled_reason,
			];
		}

		$max_len = self::get_max_len( array_keys( $subcommands ) );

		$lines = [];
		foreach ( $subcommands as $name => $data ) {
			$desc = $data['desc'];
			if ( false !== $data['disabled_reason'] ) {
				$padded_name  = str_pad( $name, $max_len );
				$colored_name = WP_CLI::colorize( '%r' . $name . '%n' ) . substr( $padded_name, strlen( $name ) );
			} else {
				$colored_name = str_pad( $name, $max_len );
			}

			$lines[] = $colored_name . "\t\t\t" . $desc;

			if ( false !== $data['disabled_reason'] ) {
				$indent  = str_repeat( ' ', $max_len ) . "\t\t\t";
				$reason  = $data['disabled_reason'] ?: 'disabled';
				$lines[] = $indent . WP_CLI::colorize( '%w' . $reason . '%n' );
			}
		}

		return $lines;
	}

	/**
	 * @param Dispatcher\CompositeCommand|Dispatcher\Subcommand $command
	 * @return string
	 */
	private static function get_help_full( $command ) {
		$out = self::get_help_as_string( $command );

		if ( $command->can_have_subcommands() ) {
			foreach ( $command->get_subcommands() as $subcommand ) {
				if ( WP_CLI::get_runner()->is_command_disabled( $subcommand ) ) {
					continue;
				}
				$out .= "\n---\n\n" . self::get_help_full( $subcommand );
			}
		}

		return $out;
	}

	/**
	 * @param Dispatcher\CompositeCommand|Dispatcher\Subcommand $command
	 * @return string
	 */
	private static function get_help_as_string( $command ) {
		$longdesc_with_links = self::parse_reference_links( $command->get_longdesc() );
		$longdesc_with_links = self::inject_argument_deprecations( $command, $longdesc_with_links );
		$out                 = self::get_initial_markdown( $command, $longdesc_with_links );

		$subcommands       = '';
		$column_subpattern = '[ \t]+[^\t]+\t+';
		if ( preg_match( '/(^## SUBCOMMANDS[^\n]*\n+' . $column_subpattern . '.+?)(?:^##|\z)/ms', $out, $matches, PREG_OFFSET_CAPTURE ) ) {
			$subcommands        = $matches[1][0];
			$subcommands_header = "## SUBCOMMANDS\n";
			$out                = substr_replace( $out, $subcommands_header, $matches[1][1], strlen( $subcommands ) );
		}

		$longdesc_sections = self::get_longdesc_sections( $longdesc_with_links );
		$out              .= $longdesc_sections;

		$out = (string) preg_replace_callback( '/([^\n]+)\n: (.+?)(\n\n|$)/s', [ __CLASS__, 'rewrap_param_desc' ], $out );
		$out = (string) preg_replace( '/^((?! |\t|##).)/m', "\t$1", $out );

		$tab = str_repeat( ' ', 2 );
		$out = str_replace( "\t", $tab, $out );

		$wordwrap_width = Shell::columns();

		$out = (string) preg_replace_callback(
			'/^( *)([^\n]+)\n/m',
			static function ( $matches ) use ( $wordwrap_width ) {
				return $matches[1] . str_replace( "\n", "\n{$matches[1]}", wordwrap( $matches[2], $wordwrap_width - strlen( $matches[1] ) ) ) . "\n";
			},
			$out
		);

		if ( $subcommands ) {
			$subcommands = (string) preg_replace_callback(
				'/^(' . $column_subpattern . ')([^\n]+)\n/m',
				static function ( $matches ) use ( $wordwrap_width, $tab ) {
					$matches[1]  = str_replace( "\t", $tab, $matches[1] );
					$matches[2]  = str_replace( "\t", $tab, $matches[2] );
					$padding_len = strlen( $matches[1] );
					$padding     = str_repeat( ' ', $padding_len );
					return $matches[1] . str_replace( "\n", "\n$padding", wordwrap( $matches[2], $wordwrap_width - $padding_len ) ) . "\n";
				},
				$subcommands
			);

			$out = str_replace( $subcommands_header, $subcommands, $out );
		}

		$out = (string) preg_replace( '/^## ([A-Z ]+)/m', WP_CLI::colorize( '%9\1%n' ), $out );

		return $out;
	}

	/**
	 * Get deprecation message for a command from its docblock.
	 *
	 * @param object $command Command instance.
	 * @return string|null Deprecation message string if deprecated, null otherwise.
	 */
	private static function get_command_deprecation_message( $command ) {
		if ( ! method_exists( $command, 'get_docparser' ) ) {
			return null;
		}

		$docparser = $command->get_docparser();
		if ( ! $docparser || ! $docparser->has_tag( 'deprecated' ) ) {
			return null;
		}

		return $docparser->get_deprecation_message();
	}

	/**
	 * Inject argument deprecation notices into help long description.
	 *
	 * @param object $command Command instance.
	 * @param string $longdesc Help long description.
	 * @return string
	 */
	private static function inject_argument_deprecations( $command, $longdesc ) {
		if ( ! method_exists( $command, 'get_docparser' ) || ! method_exists( $command, 'get_synopsis' ) ) {
			return $longdesc;
		}

		$docparser = $command->get_docparser();
		if ( ! $docparser ) {
			return $longdesc;
		}

		$synopsis_spec         = SynopsisParser::parse( $command->get_synopsis() );
		$deprecated_assoc_args = DocParser::get_deprecated_assoc_args( $synopsis_spec, $docparser );
		if ( empty( $deprecated_assoc_args ) ) {
			return $longdesc;
		}

		foreach ( $synopsis_spec as $spec ) {
			$name = isset( $spec['name'] ) && is_string( $spec['name'] ) ? $spec['name'] : '';
			if ( '' === $name || ! isset( $deprecated_assoc_args[ $name ] ) ) {
				continue;
			}

			$deprecation_message = $deprecated_assoc_args[ $name ];
			$notice              = 'Deprecated' . ( '' !== $deprecation_message ? ': ' . $deprecation_message : '.' );
			$token_raw           = $spec['token'] ?? '';
			$token_str           = is_string( $token_raw ) ? $token_raw : '';
			$token               = preg_quote( $token_str, '/' );
			$pattern             = '/^(' . $token . ')(\n:[ \t]*[^\n]*)?(\n|$)/m';
			$longdesc            = (string) preg_replace_callback(
				$pattern,
				static function ( $matches ) use ( $notice ) {
					$desc_line = isset( $matches[2] ) ? $matches[2] : '';
					if ( '' !== $desc_line && ':' !== trim( substr( $desc_line, 1 ) ) ) {
						return $matches[1] . $desc_line . ' ' . $notice . $matches[3];
					}

					return $matches[1] . "\n: " . $notice . $matches[3];
				},
				$longdesc,
				1
			);
		}

		return $longdesc;
	}

	/**
	 * Get max length of strings.
	 *
	 * @param array<string> $strings
	 * @return int
	 */
	private static function get_max_len( $strings ) {
		$max_len = 0;
		foreach ( $strings as $str ) {
			$len = strlen( $str );
			if ( $len > $max_len ) {
				$max_len = $len;
			}
		}

		return $max_len;
	}

	/**
	 * Parse reference links from longdescription.
	 *
	 * @param  string $longdesc The longdescription from the `$command->get_longdesc()`.
	 * @return string The longdescription which has links as footnote.
	 */
	private static function parse_reference_links( $longdesc ) {
		$description = self::extract_before_sections( $longdesc );

		// Process if there is description text at the head of `$longdesc`.
		if ( trim( $description ) ) {
			$pattern = '/\[([^\]]+)\]\((https?:\/\/.+?)\)/';
			if ( self::supports_hyperlinks() ) {
				$newdesc = (string) preg_replace_callback(
					$pattern,
					static function ( $matches ) {
						return self::create_hyperlink( $matches[2], $matches[1] );
					},
					$description
				);
			} else {
				$links   = []; // An array of URLs from the description.
				$newdesc = (string) preg_replace_callback(
					$pattern,
					static function ( $matches ) use ( &$links ) {
						static $count = 0;
						$count++;
						$links[] = $matches[2];
						return '[' . $matches[1] . '][' . $count . ']';
					},
					$description
				);

				$footnote = '';
				foreach ( $links as $i => $link ) {
					$n         = $i + 1;
					$footnote .= '[' . $n . '] ' . $link . "\n";
				}

				if ( $footnote ) {
					$newdesc = trim( $newdesc ) . "\n\n---\n" . $footnote;
				}
			}

			if ( trim( $description ) !== trim( $newdesc ) ) {
				$longdesc = str_replace( trim( $description ), trim( $newdesc ), $longdesc );
			}
		}

		return $longdesc;
	}

	/**
	 * Determine whether the terminal supports OSC 8 hyperlinks.
	 *
	 * @return bool
	 */
	private static function supports_hyperlinks() {
		$force_hyperlink = getenv( 'FORCE_HYPERLINK' );
		if ( false !== $force_hyperlink ) {
			$force_hyperlink = trim( $force_hyperlink );
			if ( is_numeric( $force_hyperlink ) ) {
				return (int) $force_hyperlink > 0;
			}

			return '' !== $force_hyperlink;
		}

		$is_stdout_tty = false;
		if ( function_exists( 'stream_isatty' ) ) {
			$is_stdout_tty = stream_isatty( STDOUT );
		} elseif ( function_exists( 'posix_isatty' ) ) {
			$is_stdout_tty = posix_isatty( STDOUT );
		}

		if ( ! $is_stdout_tty || getenv( 'CI' ) ) {
			return false;
		}

		if ( false !== getenv( 'WT_SESSION' )
			|| false !== getenv( 'KONSOLE_VERSION' )
			|| false !== getenv( 'DOMTERM' )
			|| 'xterm-kitty' === getenv( 'TERM' ) ) {
			return true;
		}

		$term_program         = getenv( 'TERM_PROGRAM' );
		$term_program_version = getenv( 'TERM_PROGRAM_VERSION' );
		switch ( $term_program ) {
			case 'iTerm.app':
				return false !== $term_program_version && version_compare( $term_program_version, '3.1', '>=' );

			case 'WezTerm':
				if ( false !== $term_program_version && preg_match( '/^0-unstable-\d{4}-\d{2}-\d{2}$/', $term_program_version ) ) {
					$date = substr( $term_program_version, strlen( '0-unstable-' ) );
					return $date >= '2020-06-20';
				}
				if ( false !== $term_program_version && preg_match( '/^\d{8}/', $term_program_version ) ) {
					$version = (int) substr( $term_program_version, 0, 8 );
					return $version >= 20200620;
				}
				return false;

			case 'vscode':
				if ( false !== getenv( 'CURSOR_TRACE_ID' ) ) {
					return true;
				}
				return false !== $term_program_version && version_compare( $term_program_version, '1.72', '>=' );

			case 'ghostty':
			case 'zed':
				return true;
		}

		$vte_version = getenv( 'VTE_VERSION' );
		if ( '0.50.0' === $vte_version ) {
			return false;
		}
		if ( false !== $vte_version ) {
			if ( preg_match( '/^(\d{3,4})$/', $vte_version, $matches ) ) {
				$version = $matches[1];
				$minor   = (int) substr( $version, 0, -2 );
				return $minor >= 50;
			}

			if ( preg_match( '/^(\d+)\.(\d+)/', $vte_version, $matches ) ) {
				$major = (int) $matches[1];
				$minor = (int) $matches[2];
				return $major > 0 || $minor >= 50;
			}
		}

		return in_array( getenv( 'TERM' ), [ 'alacritty', 'xterm-kitty' ], true );
	}

	/**
	 * Create an OSC 8 hyperlink.
	 *
	 * @param string $url  URL for the hyperlink.
	 * @param string $text Link text.
	 * @return string
	 */
	private static function create_hyperlink( $url, $text ) {
		$url  = (string) preg_replace( '/[\x00-\x1F\x7F-\x9F]/', '', (string) $url );
		$text = (string) preg_replace( '/[\x00-\x1F\x7F-\x9F]/', '', (string) $text );
		return "\033]8;;{$url}\033\\{$text}\033]8;;\033\\";
	}

	/**
	 * Extract description paragraphs from longdesc (content before first section header).
	 *
	 * @param  string $longdesc The longdescription from the command.
	 * @return string The description paragraphs only.
	 */
	private static function get_longdesc_description( $longdesc ) {
		return trim( self::extract_before_sections( $longdesc ) );
	}

	/**
	 * Extract section content from longdesc (content from first section header onwards).
	 *
	 * @param  string $longdesc The longdescription from the command.
	 * @return string The section content only (OPTIONS, EXAMPLES, etc.).
	 */
	private static function get_longdesc_sections( $longdesc ) {
		$sections    = '';
		$in_sections = false;
		foreach ( explode( "\n", $longdesc ) as $line ) {
			if ( ! $in_sections && 0 === strpos( $line, '##' ) ) {
				$in_sections = true;
			}
			if ( $in_sections ) {
				$sections .= $line . "\n";
			}
		}

		return $sections;
	}

	/**
	 * Extract content before first section header (##).
	 *
	 * @param  string $text The text to extract from.
	 * @return string Content before first section header.
	 */
	private static function extract_before_sections( $text ) {
		$before_sections = '';
		foreach ( explode( "\n", $text ) as $line ) {
			if ( 0 === strpos( $line, '##' ) ) {
				break;
			}
			$before_sections .= $line . "\n";
		}

		return $before_sections;
	}
}
