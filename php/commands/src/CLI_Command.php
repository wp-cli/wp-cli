<?php

use Composer\Semver\Comparator;
use WP_CLI\Completions;
use WP_CLI\Formatter;
use WP_CLI\Path;
use WP_CLI\Process;
use WP_CLI\Utils;

/**
 * Reviews current WP-CLI info, checks for updates, or views defined aliases.
 *
 * ## EXAMPLES
 *
 *     # Display the version currently installed.
 *     $ wp cli version
 *     WP-CLI 0.24.1
 *
 *     # Check for updates to WP-CLI.
 *     $ wp cli check-update
 *     Success: WP-CLI is at the latest version.
 *
 *     # Update WP-CLI to the latest stable release.
 *     $ wp cli update
 *     You have version 0.24.0. Would you like to update to 0.24.1? [y/n] y
 *     Downloading from https://github.com/wp-cli/wp-cli/releases/download/v0.24.1/wp-cli-0.24.1.phar...
 *     New version works. Proceeding to replace.
 *     Success: Updated WP-CLI to 0.24.1.
 *
 *     # Clear the internal WP-CLI cache.
 *     $ wp cli cache clear
 *     Success: Cache cleared.
 *
 * @when before_wp_load
 *
 * @phpstan-type GitHubRelease object{tag_name: string, assets: array<object{browser_download_url: string}>}
 *
 * @phpstan-type UpdateOffer array{version: string, update_type: string, package_url: string, status: string, requires_php: string}
 */
class CLI_Command extends WP_CLI_Command {

	/**
	 * Memory limit threshold for warnings (512M in bytes).
	 */
	private const MEMORY_LIMIT_WARNING_THRESHOLD = 536870912;

	/**
	 * Temporary staging file currently owned by `update()` for shutdown cleanup.
	 *
	 * @var string|null
	 */
	private $staging_file = null;

	/**
	 * @param \WP_CLI\Dispatcher\CompositeCommand|\WP_CLI\Dispatcher\Subcommand $command
	 * @param bool                                                              $include_longdesc Whether to include the longdesc field.
	 * @return array<string, mixed>
	 */
	private function command_to_array( $command, $include_longdesc = true ) {
		$dump = [
			'name'        => $command->get_name(),
			'description' => $command->get_shortdesc(),
			'hook'        => $command->get_hook(),
		];

		if ( $include_longdesc ) {
			$dump = [
				'name'        => $command->get_name(),
				'description' => $command->get_shortdesc(),
				'longdesc'    => $command->get_longdesc(),
				'hook'        => $command->get_hook(),
			];
		}

		$alias = $command->get_alias();
		if ( $alias ) {
			$dump['alias'] = $alias;
		}

		foreach ( $command->get_subcommands() as $subcommand ) {
			$dump['subcommands'][] = $this->command_to_array( $subcommand, $include_longdesc );
		}

		if ( empty( $dump['subcommands'] ) ) {
			$dump['synopsis'] = (string) $command->get_synopsis();
		}

		return $dump;
	}

	/**
	 * Prints WP-CLI version.
	 *
	 * ## EXAMPLES
	 *
	 *     # Display CLI version.
	 *     $ wp cli version
	 *     WP-CLI 0.24.1
	 *
	 * @return void
	 */
	public function version() {
		WP_CLI::line( 'WP-CLI ' . WP_CLI_VERSION );
	}

	/**
	 * Prints various details about the WP-CLI environment.
	 *
	 * Helpful for diagnostic purposes, this command shares:
	 *
	 * * OS information.
	 * * Shell information.
	 * * PHP binary used.
	 * * PHP binary version.
	 * * PHP memory limit.
	 * * OS virtual memory limit (`ulimit -v`), where it can be determined.
	 * * php.ini configuration file used (which is typically different than web).
	 * * WP-CLI root dir: where WP-CLI is installed (if non-Phar install).
	 * * WP-CLI global config: where the global config YAML file is located.
	 * * WP-CLI project config: where the project config YAML file is located.
	 * * WP-CLI version: currently installed version.
	 *
	 * See [config docs](https://make.wordpress.org/cli/handbook/references/config/) for more details on global
	 * and project config YAML files.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: list
	 * options:
	 *   - list
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Display various data about the CLI environment.
	 *     $ wp cli info
	 *     OS:  Linux 4.10.0-42-generic #46~16.04.1-Ubuntu SMP Mon Dec 4 15:57:59 UTC 2017 x86_64
	 *     Shell:   /usr/bin/zsh
	 *     PHP binary:  /usr/bin/php
	 *     PHP version: 7.1.12-1+ubuntu16.04.1+deb.sury.org+1
	 *     PHP memory limit: 512M
	 *     OS virtual memory limit (ulimit -v): unlimited
	 *     php.ini used:    /etc/php/7.1/cli/php.ini
	 *     WP-CLI root dir:    phar://wp-cli.phar
	 *     WP-CLI packages dir:    /home/person/.wp-cli/packages/
	 *     WP-CLI global config:
	 *     WP-CLI project config:
	 *     WP-CLI version: 1.5.0
	 *
	 * @param string[]              $args       Positional arguments. Unused.
	 * @param array{format: string} $assoc_args Associative arguments.
	 * @return void
	 */
	public function info( $args, $assoc_args ) {
		$system_os = sprintf(
			'%s %s %s %s',
			php_uname( 's' ),
			php_uname( 'r' ),
			php_uname( 'v' ),
			php_uname( 'm' )
		);

		$shell = getenv( 'SHELL' );
		if ( ! $shell && Utils\is_windows() ) {
			$shell = getenv( 'ComSpec' );
		}

		$php_bin = Utils\get_php_binary();

		$runner = WP_CLI::get_runner();

		$packages_dir = $runner->get_packages_dir_path();
		if ( ! is_dir( $packages_dir ) ) {
			$packages_dir = null;
		}

		$memory_limit              = ini_get( 'memory_limit' );
		$os_virtual_memory         = $this->get_virtual_memory_ulimit();
		$os_virtual_memory_display = is_int( $os_virtual_memory )
			? $this->format_kilobytes( $os_virtual_memory )
			: $os_virtual_memory;

		/**
		 * @var string|false $cfg_file_path
		 */
		$cfg_file_path = get_cfg_var( 'cfg_file_path' );

		// After a restart with OPcache's file cache, PHP runs with a temporary ini file,
		// which keeps the path of the original php.ini file in `wp_cli.php_ini`.
		$original_ini = get_cfg_var( 'wp_cli.php_ini' );
		if ( is_string( $original_ini ) ) {
			$cfg_file_path = '' !== $original_ini ? $original_ini : false;
		}

		if ( Utils\get_flag_value( $assoc_args, 'format' ) === 'json' ) {
			$info = [
				'system_os'                => $system_os,
				'shell'                    => $shell,
				'php_binary_path'          => $php_bin,
				'php_version'              => PHP_VERSION,
				'php_memory_limit'         => $memory_limit,
				'os_virtual_memory_limit'  => $os_virtual_memory_display,
				'php_ini_used'             => $cfg_file_path,
				'mysql_binary_path'        => Utils\get_mysql_binary_path(),
				'mysql_version'            => Utils\get_mysql_version(),
				'sql_modes'                => Utils\get_sql_modes(),
				'wp_cli_dir_path'          => WP_CLI_ROOT,
				'wp_cli_vendor_path'       => WP_CLI_VENDOR_DIR,
				'wp_cli_phar_path'         => defined( 'WP_CLI_PHAR_PATH' ) ? WP_CLI_PHAR_PATH : '',
				'wp_cli_packages_dir_path' => $packages_dir ? Path::normalize( $packages_dir ) : null,
				'wp_cli_cache_dir_path'    => Path::normalize( Utils\get_cache_dir() ),
				'global_config_path'       => Path::normalize( (string) $runner->global_config_path ),
				'project_config_path'      => Path::normalize( (string) $runner->project_config_path ),
				'wp_cli_version'           => WP_CLI_VERSION,
			];

			WP_CLI::line( (string) json_encode( $info ) );
		} else {
			WP_CLI::line( "OS:\t" . $system_os );
			WP_CLI::line( "Shell:\t" . $shell );
			WP_CLI::line( "PHP binary:\t" . $php_bin );
			WP_CLI::line( "PHP version:\t" . PHP_VERSION );
			WP_CLI::line( "PHP memory limit:\t" . $memory_limit );
			WP_CLI::line( "OS virtual memory limit (ulimit -v):\t" . $os_virtual_memory_display );
			WP_CLI::line( "php.ini used:\t" . $cfg_file_path );
			WP_CLI::line( "MySQL binary:\t" . Utils\get_mysql_binary_path() );
			WP_CLI::line( "MySQL version:\t" . Utils\get_mysql_version() );
			WP_CLI::line( "SQL modes:\t" . implode( ',', Utils\get_sql_modes() ) );
			WP_CLI::line( "WP-CLI root dir:\t" . WP_CLI_ROOT );
			WP_CLI::line( "WP-CLI vendor dir:\t" . WP_CLI_VENDOR_DIR );
			WP_CLI::line( "WP_CLI phar path:\t" . ( defined( 'WP_CLI_PHAR_PATH' ) ? WP_CLI_PHAR_PATH : '' ) );
			WP_CLI::line( "WP-CLI packages dir:\t" . $packages_dir );
			WP_CLI::line( "WP-CLI cache dir:\t" . Utils\get_cache_dir() );
			WP_CLI::line( "WP-CLI global config:\t" . $runner->global_config_path );
			WP_CLI::line( "WP-CLI project config:\t" . $runner->project_config_path );
			WP_CLI::line( "WP-CLI version:\t" . WP_CLI_VERSION );
		}

		// Emit a warning if the memory limit is set to a low value.
		$this->check_memory_limit( $memory_limit, $os_virtual_memory );
	}

	/**
	 * Checks if the PHP memory limit is too low and emits a warning if needed.
	 *
	 * Also checks for a restrictive OS-level virtual memory limit (`ulimit -v`),
	 * which is a separate constraint from PHP's `memory_limit` and a common
	 * cause of "mmap() failed: Cannot allocate memory" errors on shared hosting
	 * even when `memory_limit` itself looks sufficient.
	 *
	 * @param string     $memory_limit         The current memory limit value from ini_get().
	 * @param int|string $os_virtual_memory_kb The `ulimit -v` value in kilobytes, or 'unlimited'/'n/a'.
	 * @return void
	 */
	private function check_memory_limit( $memory_limit, $os_virtual_memory_kb = 'n/a' ) {
		// Convert memory limit string (e.g., "256M", "1G") to bytes. Returns -1 if unlimited.
		$php_limit_bytes = ( '-1' === $memory_limit ) ? -1 : $this->convert_to_bytes( $memory_limit );

		// Warn if limit is below 512M.
		// This is a reasonable threshold for CLI operations.
		if ( $php_limit_bytes > 0 && $php_limit_bytes < self::MEMORY_LIMIT_WARNING_THRESHOLD ) {
			WP_CLI::warning(
				sprintf(
					'PHP memory limit is set to %s. This may be too low for some WP-CLI operations. Consider increasing it to at least 512M or setting it to -1 (unlimited) for CLI usage.',
					$memory_limit
				)
			);
		}

		if ( ! is_int( $os_virtual_memory_kb ) ) {
			return;
		}

		// When PHP's own memory_limit is unlimited, fall back to the same
		// threshold used above as a reasonable reference point.
		$reference_bytes = ( -1 === $php_limit_bytes ) ? self::MEMORY_LIMIT_WARNING_THRESHOLD : $php_limit_bytes;
		$os_limit_bytes  = $os_virtual_memory_kb * 1024;

		if ( $reference_bytes > 0 && $os_limit_bytes < $reference_bytes ) {
			$php_limit_description = ( -1 === $php_limit_bytes )
				? 'unlimited'
				: $memory_limit;

			WP_CLI::warning(
				sprintf(
					"This shell's OS-level virtual memory limit (`ulimit -v`) is set to %s, which is lower than PHP's memory limit (%s). This is a common cause of \"mmap() failed: Cannot allocate memory\" errors even though memory_limit itself looks sufficient. Increasing memory_limit will not help; ask your hosting provider to raise the OS-level limit instead.",
					$this->format_kilobytes( $os_virtual_memory_kb ),
					$php_limit_description
				)
			);
		}
	}

	/**
	 * Gets the OS-level virtual memory limit (`ulimit -v`) currently in effect for this process, in kilobytes.
	 *
	 * `ulimit -v` maps to the POSIX `RLIMIT_AS` resource limit, which caps the
	 * total virtual address space a process may map. It is inherited by child
	 * processes, so shelling out to a fresh `sh` reports the limit already in
	 * effect for the running PHP process. This is distinct from PHP's own
	 * `memory_limit` setting, and some hosting environments (e.g. restrictive
	 * SSH jails) constrain it independently, and often more tightly.
	 *
	 * @return int|string The limit in kilobytes, 'unlimited', or 'n/a' if it could not be determined.
	 */
	private function get_virtual_memory_ulimit() {
		if ( Utils\is_windows() || ! function_exists( 'shell_exec' ) ) {
			return 'n/a';
		}

		$output = @shell_exec( 'ulimit -v 2>/dev/null' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! is_string( $output ) || '' === trim( $output ) ) {
			return 'n/a';
		}

		$output = trim( $output );

		if ( ! is_numeric( $output ) ) {
			return 'unlimited';
		}

		return (int) $output;
	}

	/**
	 * Formats a kilobyte value as a human-readable string (e.g. "512M").
	 *
	 * @param int $kilobytes The value in kilobytes.
	 * @return string
	 */
	private function format_kilobytes( $kilobytes ) {
		$units      = [ 'K', 'M', 'G', 'T' ];
		$last_index = count( $units ) - 1;
		$value      = (float) $kilobytes;
		$index      = 0;

		while ( $value >= 1024 && $index < $last_index ) {
			$value /= 1024;
			++$index;
		}

		$value = floor( $value * 100 ) / 100;

		if ( floor( $value ) === $value ) {
			$value = (int) $value;
		}

		return $value . $units[ $index ];
	}

	/**
	 * Converts a memory limit string to bytes.
	 *
	 * @param string $value The memory limit value (e.g., "256M", "1G", "512K", "2.5G").
	 * @return int The value in bytes, or -1 if unlimited.
	 */
	private function convert_to_bytes( $value ) {
		$value = trim( $value );

		if ( '-1' === $value ) {
			return -1;
		}

		// Handle empty string or invalid values.
		if ( empty( $value ) ) {
			return 0;
		}

		$last = strtolower( $value[ strlen( $value ) - 1 ] );

		// Extract numeric value before converting.
		if ( ! is_numeric( $last ) ) {
			$numeric_value = (float) substr( $value, 0, -1 );
		} else {
			$numeric_value = (float) $value;
			$last          = '';
		}

		switch ( $last ) {
			case 'g':
				$numeric_value *= 1024;
				// Fall through.
			case 'm':
				$numeric_value *= 1024;
				// Fall through.
			case 'k':
				$numeric_value *= 1024;
		}

		return (int) $numeric_value;
	}

	/**
	 * Checks to see if there is a newer version of WP-CLI available.
	 *
	 * Queries the GitHub releases API. Returns available versions if there are
	 * updates available, or success message if using the latest release.
	 *
	 * Unauthenticated requests to the GitHub API are rate limited to 60 per hour
	 * per IP address. If you are experiencing rate limit issues, you can generate
	 * a GitHub personal access token and set the GITHUB_TOKEN environment variable
	 * before running this command. Authenticated requests have a higher rate limit
	 * of 5,000 per hour. The token only needs public repository read access (no
	 * specific scopes required for public data).
	 *
	 * ## OPTIONS
	 *
	 * [--patch]
	 * : Only list patch updates.
	 *
	 * [--minor]
	 * : Only list minor updates.
	 *
	 * [--major]
	 * : Only list major updates.
	 *
	 * [--field=<field>]
	 * : Prints the value of a single field for each update.
	 *
	 * [--fields=<fields>]
	 * : Limit the output to specific object fields. Defaults to version,update_type,package_url,status,requires_php.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - count
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Check for update.
	 *     $ wp cli check-update
	 *     Success: WP-CLI is at the latest version.
	 *
	 *     # Check for update and new version is available.
	 *     $ wp cli check-update
	 *     +---------+-------------+-------------------------------------------------------------------------------+
	 *     | version | update_type | package_url                                                                   |
	 *     +---------+-------------+-------------------------------------------------------------------------------+
	 *     | 0.24.1  | patch       | https://github.com/wp-cli/wp-cli/releases/download/v0.24.1/wp-cli-0.24.1.phar |
	 *     +---------+-------------+-------------------------------------------------------------------------------+
	 *
	 *     # Check for update using a GitHub token to increase rate limit.
	 *     $ GITHUB_TOKEN=ghp_... wp cli check-update
	 *     Success: WP-CLI is at the latest version.
	 *
	 * @subcommand check-update
	 *
	 * @param string[] $args Positional arguments. Unused.
	 * @param array{patch?: bool, minor?: bool, major?: bool, field?: string, fields?: string, format: string} $assoc_args Associative arguments.
	 * @return void
	 */
	public function check_update( $args, $assoc_args ) {
		$updates = $this->get_updates( $assoc_args );

		if ( $updates ) {
			$formatter = new Formatter(
				$assoc_args,
				[ 'version', 'update_type', 'package_url', 'status', 'requires_php' ]
			);
			$formatter->display_items( $updates );
		} elseif ( empty( $assoc_args['format'] ) || 'table' === $assoc_args['format'] ) {
			$update_type = $this->get_update_type_str( $assoc_args );
			WP_CLI::success( "WP-CLI is at the latest{$update_type}version." );
		}
	}

	/**
	 * Updates WP-CLI to the latest release.
	 *
	 * Default behavior is to check the releases API for the newest stable
	 * version, and prompt if one is available.
	 *
	 * By default the update stays within the current major version: a new major
	 * release is not offered unless `--major` is passed. This prevents unintentionally
	 * accepting breaking changes. When no update within the current major is available,
	 * a newer major is announced along with the `--major` flag needed to install it.
	 *
	 * Use `--stable` to install or reinstall the latest stable version.
	 *
	 * Use `--nightly` to install the latest built version of the main branch.
	 * While not recommended for production, nightly contains the latest and
	 * greatest, and should be stable enough for development and staging
	 * environments.
	 *
	 * Only works for the Phar installation mechanism.
	 *
	 * Unauthenticated requests to the GitHub API are rate limited to 60 per hour
	 * per IP address. If you are experiencing rate limit issues, you can generate
	 * a GitHub personal access token and set the GITHUB_TOKEN environment variable
	 * before running this command. Authenticated requests have a higher rate limit
	 * of 5,000 per hour. The token only needs public repository read access (no
	 * specific scopes required for public data).
	 *
	 * ## OPTIONS
	 *
	 * [--patch]
	 * : Only perform patch updates.
	 *
	 * [--minor]
	 * : Only perform minor updates.
	 *
	 * [--major]
	 * : Only perform major updates, and allow crossing a major-version boundary.
	 *
	 * [--stable]
	 * : Update to the latest stable release. Skips update availability check.
	 *
	 * [--nightly]
	 * : Update to the latest built version of the main branch. Potentially unstable.
	 *
	 * [--yes]
	 * : Do not prompt for confirmation.
	 *
	 * [--insecure]
	 * : Retry without certificate validation if TLS handshake fails. Note: This makes the request vulnerable to a MITM attack.
	 *
	 * ## EXAMPLES
	 *
	 *     # Update CLI.
	 *     $ wp cli update
	 *     You are currently using WP-CLI version 0.24.0. Would you like to update to 0.24.1? [y/n] y
	 *     Downloading from https://github.com/wp-cli/wp-cli/releases/download/v0.24.1/wp-cli-0.24.1.phar...
	 *     New version works. Proceeding to replace.
	 *     Success: Updated WP-CLI to 0.24.1.
	 *
	 *     # Update CLI using a GitHub token to increase rate limit.
	 *     $ GITHUB_TOKEN=ghp_... wp cli update
	 *     You are currently using WP-CLI version 0.24.0. Would you like to update to 0.24.1? [y/n] y
	 *     Downloading from https://github.com/wp-cli/wp-cli/releases/download/v0.24.1/wp-cli-0.24.1.phar...
	 *     New version works. Proceeding to replace.
	 *     Success: Updated WP-CLI to 0.24.1.
	 *
	 *     # A new major version is available but withheld by default.
	 *     $ wp cli update
	 *     A new major version (3.0.0) is available. Run `wp cli update --major` to update across major versions.
	 *     Success: WP-CLI is at the latest version.
	 *
	 *     # Update across a major version explicitly.
	 *     $ wp cli update --major
	 *     You have version 2.12.0. Would you like to update to 3.0.0? [y/n] y
	 *     Success: Updated WP-CLI to 3.0.0.
	 *
	 * @param string[] $args Positional arguments. Unused.
	 * @param array{patch?: bool, minor?: bool, major?: bool, stable?: bool, nightly?: bool, yes?: bool, insecure?: bool} $assoc_args Associative arguments.
	 * @return void
	 */
	public function update( $args, $assoc_args ) {
		if ( ! Path::inside_phar() ) {
			WP_CLI::error( 'You can only self-update Phar files.' );
		}

		/**
		 * @var string[] $argv
		 */
		$argv = $_SERVER['argv'];

		$old_phar = (string) realpath( $argv[0] );

		if ( ! is_writable( $old_phar ) ) {
			WP_CLI::error( sprintf( '%s is not writable by current user.', $old_phar ) );
		} elseif ( ! is_writable( dirname( $old_phar ) ) ) {
			WP_CLI::error( sprintf( '%s is not writable by current user.', dirname( $old_phar ) ) );
		}

		if ( Utils\get_flag_value( $assoc_args, 'nightly' ) ) {
			$this->check_manifest_php_requirement( 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli-nightly.manifest.json', $assoc_args );
			WP_CLI::confirm( sprintf( 'You are currently using WP-CLI version %s. Would you like to update to the latest nightly version?', WP_CLI_VERSION ), $assoc_args );
			$download_url = 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli-nightly.phar';
			$sha512_url   = 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli-nightly.phar.sha512';
		} elseif ( Utils\get_flag_value( $assoc_args, 'stable' ) ) {
			$this->check_manifest_php_requirement( 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.manifest.json', $assoc_args );
			WP_CLI::confirm( sprintf( 'You are currently using WP-CLI version %s. Would you like to update to the latest stable release?', WP_CLI_VERSION ), $assoc_args );
			$download_url = 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar';
			$sha512_url   = 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar.sha512';
		} else {

			$updates = $this->get_updates( $assoc_args );

			$include_major = (bool) Utils\get_flag_value( $assoc_args, 'major', false );

			/**
			 * @phpstan-var UpdateOffer|null $newest
			 */
			$newest = $this->select_update_offer( is_array( $updates ) ? $updates : [], $include_major );

			if ( ! $newest ) {
				$update_type = $this->get_update_type_str( $assoc_args );
				WP_CLI::success( "WP-CLI is at the latest{$update_type}version." );
				return;
			}

			WP_CLI::confirm( sprintf( 'You have version %s. Would you like to update to %s?', WP_CLI_VERSION, $newest['version'] ), $assoc_args );

			$download_url = $newest['package_url'];
			$sha512_url   = str_replace( '.phar', '.phar.sha512', $download_url );
		}

		WP_CLI::log( sprintf( 'Downloading from %s...', $download_url ) );

		$temp               = Utils\make_temp_file( 'wp_', '.phar' );
		$this->staging_file = $temp;
		register_shutdown_function(
			function () {
				if ( null !== $this->staging_file && file_exists( $this->staging_file ) ) {
					$this->cleanup_staging_file( $this->staging_file );
				}
			}
		);

		$this->download_phar( $download_url, $temp, $assoc_args );

		$this->validate_hash( $temp, $sha512_url );

		$allow_root   = WP_CLI::get_runner()->config['allow-root'] ? '--allow-root' : '';
		$php_binary   = escapeshellarg( Utils\get_php_binary() );
		$escaped_temp = escapeshellarg( $temp );
		$process      = Process::create( "{$php_binary} {$escaped_temp} --info {$allow_root}" );
		$result       = $process->run();
		if ( 0 !== $result->return_code || false === stripos( $result->stdout, 'WP-CLI version' ) ) {
			$this->cleanup_staging_file( $temp );
			$multi_line = explode( PHP_EOL, $result->stderr );
			WP_CLI::error_multi_line( $multi_line );
			WP_CLI::error( 'The downloaded PHAR is broken, try running wp cli update again.' );
		}

		WP_CLI::log( 'New version works. Proceeding to replace.' );

		$mode = fileperms( $old_phar ) & 511;

		if ( false === chmod( $temp, $mode ) ) {
			$this->cleanup_staging_file( $temp );
			WP_CLI::error( sprintf( 'Cannot chmod %s.', $temp ) );
		}

		$temp               = realpath( $temp ) ?: $temp;
		$this->staging_file = $temp;

		class_exists( '\cli\Colors' ); // This autoloads \cli\Colors - after we move the file we no longer have access to this class.

		$this->replace_current_phar( $temp, $old_phar );

		if ( Utils\get_flag_value( $assoc_args, 'nightly', false ) ) {
			$updated_version = 'the latest nightly release';
		} elseif ( Utils\get_flag_value( $assoc_args, 'stable', false ) ) {
			$updated_version = 'the latest stable release';
		} else {
			$updated_version = isset( $newest['version'] ) ? $newest['version'] : '<not provided>';
		}
		WP_CLI::success( sprintf( 'Updated WP-CLI to %s.', $updated_version ) );
	}

	/**
	 * Checks if the manifest at the given URL specifies a PHP version requirement
	 * higher than the currently running PHP version, and exits with an error if so.
	 *
	 * @param string               $manifest_url URL of the manifest JSON file.
	 * @param array<string, mixed> $assoc_args   Associative arguments passed to the update command.
	 * @return void
	 *
	 * @throws \WP_CLI\ExitException
	 */
	private function check_manifest_php_requirement( $manifest_url, $assoc_args ) {
		$options = [
			'timeout'  => 30,
			'insecure' => (bool) Utils\get_flag_value( $assoc_args, 'insecure', false ),
		];

		$manifest_data = $this->get_manifest_data( $manifest_url, [], $options );

		if (
			isset( $manifest_data->requires_php ) &&
			! $this->is_php_version_compatible( $manifest_data->requires_php )
		) {
			WP_CLI::error(
				sprintf(
					'The requested update requires PHP %s or higher. You are currently running PHP %s.',
					$manifest_data->requires_php,
					PHP_VERSION
				)
			);
		}
	}

	/**
	 * Fetches and parses a manifest JSON file.
	 *
	 * @param string               $url     Manifest URL.
	 * @param array<string,string> $headers Request headers.
	 * @param array<string, mixed> $options Request options.
	 * @return object{requires_php?: string}|null Manifest data object, or null on failure.
	 */
	private function get_manifest_data( $url, array $headers = [], array $options = [] ) {
		$response = Utils\http_request( 'GET', $url, null, $headers, $options );

		if ( $response->success && 200 === (int) $response->status_code ) {
			/**
			 * WP-CLI manifest.json data.
			 *
			 * @var object{requires_php?: string}|null $manifest_data
			 */
			$manifest_data = json_decode( $response->body, false );
			return $manifest_data;
		}

		return null;
	}

	/**
	 * Checks if the current PHP version satisfies a requires_php constraint.
	 *
	 * @param string|null $requires_php Minimum PHP version required, if specified.
	 * @return bool True if compatible or no requirement specified, false otherwise.
	 */
	private function is_php_version_compatible( $requires_php ) {
		if ( empty( $requires_php ) ) {
			return true;
		}

		return Comparator::greaterThanOrEqualTo( PHP_VERSION, $requires_php );
	}

	/**
	 * Replaces the current Phar with the newly downloaded one.
	 *
	 * @param string $temp         Path to the newly downloaded Phar.
	 * @param string $current_phar Path to the current Phar.
	 * @return void
	 */
	private function replace_current_phar( $temp, $current_phar ) {
		if ( Utils\is_windows() ) {
			$bak_file = $current_phar . '.bak';
			@unlink( $bak_file );
			if ( file_exists( $bak_file ) ) {
				$this->cleanup_staging_file( $temp );
				WP_CLI::error( sprintf( 'Cannot remove existing backup %s.', $bak_file ) );
			}

			if ( ! @rename( $current_phar, $bak_file ) ) {
				$rename_error = error_get_last();
				$this->cleanup_staging_file( $temp );
				WP_CLI::error(
					sprintf(
						'Cannot rename %s to backup %s%s',
						$current_phar,
						$bak_file,
						isset( $rename_error['message'] ) ? ': ' . $rename_error['message'] : '.'
					)
				);
			}

			if ( ! @rename( $temp, $current_phar ) ) {
				$move_error       = error_get_last();
				$revert_succeeded = @rename( $bak_file, $current_phar ); // Revert backup.
				$this->cleanup_staging_file( $temp ); // Cleanup.

				$message = sprintf(
					'Cannot move %s to %s%s',
					$temp,
					$current_phar,
					isset( $move_error['message'] ) ? ': ' . $move_error['message'] : '.'
				);

				if ( $revert_succeeded ) {
					$message .= ' The original Phar was successfully restored.';
				} else {
					$revert_error = error_get_last();
					$message     .= sprintf(
						' Additionally, restoring the original Phar from backup failed%s. The backup file remains at %s for manual recovery.',
						isset( $revert_error['message'] ) ? ': ' . $revert_error['message'] : '.',
						$bak_file
					);
				}

				WP_CLI::error( $message );
			}

			if ( $this->staging_file === $temp ) {
				$this->staging_file = null;
			}

			@unlink( $bak_file ); // Silently try to remove, will fail if still locked by current process.
		} elseif ( ! @rename( $temp, $current_phar ) ) {
			$move_error = error_get_last();
			$this->cleanup_staging_file( $temp ); // Cleanup.
			WP_CLI::error(
				sprintf(
					'Cannot move %s to %s%s',
					$temp,
					$current_phar,
					isset( $move_error['message'] ) ? ': ' . $move_error['message'] : '.'
				)
			);
		} elseif ( $this->staging_file === $temp ) {
			$this->staging_file = null;
		}
	}

	/**
	 * Removes a temporary staging file and disarms shutdown cleanup once removed.
	 *
	 * @param string $file Path to the temporary file.
	 * @return void
	 */
	private function cleanup_staging_file( $file ): void {
		$removed = @unlink( $file ) || ! file_exists( $file );
		if ( $removed && $this->staging_file === $file ) {
			$this->staging_file = null;
		}
	}

	/**
	 * Downloads the release Phar to a temporary file and validates the download.
	 *
	 * @param string               $download_url URL of the Phar to download.
	 * @param string               $temp         Path to the temporary destination file.
	 * @param array<string, mixed> $assoc_args   Associative arguments passed to the update command.
	 * @return void
	 *
	 * @throws \WP_CLI\ExitException
	 */
	private function download_phar( $download_url, $temp, $assoc_args ): void {
		$headers = [];
		$options = [
			'timeout'       => 600,  // 10 minutes ought to be enough for everybody.
			'filename'      => $temp,
			'insecure'      => (bool) Utils\get_flag_value( $assoc_args, 'insecure', false ),
			'halt_on_error' => false,
		];

		try {
			$response = Utils\http_request( 'GET', $download_url, null, $headers, $options );
		} catch ( \RuntimeException $exception ) {
			$this->cleanup_staging_file( $temp );
			WP_CLI::error( $exception->getMessage() );
		}

		$this->validate_download( $response, $temp );
	}

	/**
	 * Validates the HTTP response and downloaded file for a release Phar.
	 *
	 * @param \Requests_Response|\WpOrg\Requests\Response $response HTTP response object.
	 * @param string                                      $file     Path to the downloaded file.
	 * @return void
	 *
	 * @throws \WP_CLI\ExitException
	 */
	private function validate_download( $response, $file ): void {
		if ( ! $response->success || 200 !== (int) $response->status_code ) {
			$this->cleanup_staging_file( $file );
			WP_CLI::error(
				sprintf(
					'Failed to download release (HTTP code %d).',
					(int) $response->status_code
				)
			);
		}

		clearstatcache( true, $file );

		if ( ! file_exists( $file ) || ! is_readable( $file ) ) {
			$this->cleanup_staging_file( $file );
			WP_CLI::error( sprintf( 'Downloaded file could not be written to or read from disk: %s', $file ) );
		}

		$file_size = filesize( $file );
		if ( false === $file_size || 0 === $file_size ) {
			$this->cleanup_staging_file( $file );
			WP_CLI::error( 'Failed to download release: the downloaded file is empty.' );
		}

		$content_length   = isset( $response->headers['content-length'] ) && is_string( $response->headers['content-length'] )
			? trim( $response->headers['content-length'] )
			: null;
		$content_encoding = isset( $response->headers['content-encoding'] ) && is_string( $response->headers['content-encoding'] )
			? trim( $response->headers['content-encoding'] )
			: null;

		WP_CLI::debug(
			sprintf(
				'Download response: HTTP %d, Content-Length: %s, Content-Encoding: %s, File size: %d bytes.',
				(int) $response->status_code,
				null !== $content_length ? addcslashes( $content_length, "\x00..\x1F\x7F..\x9F" ) : 'none',
				null !== $content_encoding ? addcslashes( $content_encoding, "\x00..\x1F\x7F..\x9F" ) : 'none',
				$file_size
			),
			'cli'
		);

		$is_uncompressed = null === $content_encoding
			|| '' === $content_encoding
			|| 'identity' === strtolower( $content_encoding );

		if (
			$is_uncompressed
			&& null !== $content_length
			&& 1 === preg_match( '/^\d+$/', $content_length )
		) {
			$expected_size = (int) $content_length;
			if ( $file_size !== $expected_size ) {
				$this->cleanup_staging_file( $file );
				WP_CLI::error(
					sprintf(
						'Failed to download release: downloaded file size (%d bytes) does not match expected Content-Length (%d bytes). Check your network connection and available disk space in %s.',
						$file_size,
						$expected_size,
						dirname( $file )
					)
				);
			}
		}
	}

	/**
	 * @param string $file       Release file path.
	 * @param string $sha512_url URL to sha512 hash.
	 *
	 * @throws \WP_CLI\ExitException
	 */
	private function validate_hash( $file, $sha512_url ): void {
		// Note: Utils\http_request() is intentionally called without the 'insecure' option
		// to ensure hash fetches remain TLS certificate-verified even if --insecure was used for downloading the phar.

		// SHA-512 is required; an unfetchable or mismatched SHA-512 is fatal.
		try {
			$response = Utils\http_request( 'GET', $sha512_url, null, [], [ 'halt_on_error' => false ] );
		} catch ( \RuntimeException $exception ) {
			$this->cleanup_staging_file( $file );
			WP_CLI::error( $exception->getMessage() );
		}

		if ( ! $response->success || 200 !== (int) $response->status_code ) {
			$this->cleanup_staging_file( $file );
			WP_CLI::error( sprintf( "Couldn't access sha512 hash for release (HTTP code %d).", (int) $response->status_code ) );
		}

		$release_sha512 = strtolower( trim( $response->body ) );
		if ( 1 !== preg_match( '/^[0-9a-f]{128}$/', $release_sha512 ) ) {
			$this->cleanup_staging_file( $file );
			WP_CLI::error( 'Invalid sha512 hash received for release.' );
		}

		$file_sha512 = is_readable( $file ) ? hash_file( 'sha512', $file ) : false;
		if ( false === $file_sha512 ) {
			$this->cleanup_staging_file( $file );
			WP_CLI::error( "Couldn't compute sha512 hash for downloaded file." );
		}

		if ( $file_sha512 !== $release_sha512 ) {
			$this->cleanup_staging_file( $file );
			WP_CLI::error( "sha512 hash for download ($file_sha512) is different than the release hash ($release_sha512)." );
		}

		WP_CLI::log( "sha512 hash verified: $release_sha512" );
	}

	/**
	 * Returns update information.
	 *
	 * @param array<string, mixed> $assoc_args
	 * @return array<array-key, UpdateOffer>|false
	 */
	private function get_updates( $assoc_args ) {
		$url = 'https://api.github.com/repos/wp-cli/wp-cli/releases?per_page=100';

		$options = [
			'timeout'  => 30,
			'insecure' => (bool) Utils\get_flag_value( $assoc_args, 'insecure', false ),
		];

		$headers = [
			'Accept' => 'application/json',
		];

		$github_token = getenv( 'GITHUB_TOKEN' );
		if ( false !== $github_token ) {
			$headers['Authorization'] = 'token ' . $github_token;
		}

		$response = Utils\http_request( 'GET', $url, null, $headers, $options );

		if ( ! $response->success || 200 !== $response->status_code ) {
			$error_message = sprintf( 'Failed to get latest version (HTTP code %d).', (int) $response->status_code );
			if ( 403 === $response->status_code ) {
				$error_message .= ' This is due to GitHub API rate limiting.';
				if ( false === $github_token ) {
					$error_message .= ' Try using a GITHUB_TOKEN environment variable to authenticate with GitHub and get a higher rate limit.';
					$error_message .= ' See https://docs.github.com/en/rest/overview/resources-in-the-rest-api#rate-limiting for more information.';
				}
			}
			WP_CLI::error( $error_message );
		}

		/**
		 * @phpstan-var GitHubRelease[] $release_data
		 */
		$release_data = json_decode( $response->body, false );

		$updates = [
			'major' => false,
			'minor' => false,
			'patch' => false,
		];

		$updates_unavailable = [];

		foreach ( $release_data as $release ) {

			// Get rid of leading "v" if there is one set.
			$release_version = $release->tag_name;
			if ( 'v' === substr( $release_version, 0, 1 ) ) {
				$release_version = ltrim( $release_version, 'v' );
			}

			$update_type = Utils\get_named_sem_ver( $release_version, WP_CLI_VERSION );

			if ( ! $update_type ) {
				continue;
			}

			// Release is older than one we already have on file.
			if ( ! empty( $updates[ $update_type ] ) && ! Comparator::greaterThan( $release_version, $updates[ $update_type ]['version'] ) ) {
				continue;
			}

			$package_url = null;

			/**
			 * WP-CLI manifest.json data.
			 *
			 * @var object{requires_php?: string}|null $manifest_data
			 */
			$manifest_data = null;

			foreach ( $release->assets as $asset ) {
				if ( ! isset( $asset->browser_download_url ) ) {
					continue;
				}

				if ( substr( $asset->browser_download_url, - strlen( '.phar' ) ) === '.phar' ) {
					$package_url = $asset->browser_download_url;
				}

				// The manifest.json file, if it exists, contains information about PHP version requirements and similar.
				if ( substr( $asset->browser_download_url, - strlen( 'manifest.json' ) ) === 'manifest.json' ) {
					$manifest_data = $this->get_manifest_data( $asset->browser_download_url, $headers, $options );
				}
			}

			if ( ! $package_url ) {
				continue;
			}

			// Release requires a newer version of PHP.
			if (
				isset( $manifest_data->requires_php ) &&
				! $this->is_php_version_compatible( $manifest_data->requires_php )
			) {
				$updates_unavailable[] = [
					'version'      => $release_version,
					'update_type'  => $update_type,
					'package_url'  => $package_url,
					'status'       => 'unavailable',
					'requires_php' => $manifest_data->requires_php,
				];
			} else {
				$updates[ $update_type ] = [
					'version'      => $release_version,
					'update_type'  => $update_type,
					'package_url'  => $package_url,
					'status'       => 'available',
					'requires_php' => isset( $manifest_data->requires_php ) ? $manifest_data->requires_php : '',
				];
			}
		}

		$updates_available = [];
		foreach ( $updates as $type => $update ) {
			if ( false !== $update ) {
				$updates_available[ $type ] = $update;
			}
		}
		$updates = $updates_available;

		foreach ( [ 'major', 'minor', 'patch' ] as $type ) {
			if ( true === Utils\get_flag_value( $assoc_args, $type ) ) {
				return ! empty( $updates[ $type ] ) ? [ $updates[ $type ] ] : false;
			}
		}

		if ( empty( $updates ) && preg_match( '#-alpha-(.+)$#', WP_CLI_VERSION, $matches ) ) {
			$version_url = 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/NIGHTLY_VERSION';
			$response    = Utils\http_request( 'GET', $version_url, null, [], $options );
			if ( ! $response->success || 200 !== $response->status_code ) {
				WP_CLI::error( sprintf( 'Failed to get current nightly version (HTTP code %d)', (int) $response->status_code ) );
			}
			$nightly_version = trim( $response->body );

			if ( WP_CLI_VERSION !== $nightly_version ) {
				// The manifest.json file, if it exists, contains information about PHP version requirements and similar.
				$manifest_data = $this->get_manifest_data( 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli-nightly.manifest.json', $headers, $options );

				// Release requires a newer version of PHP.
				if (
					isset( $manifest_data->requires_php ) &&
					! $this->is_php_version_compatible( $manifest_data->requires_php )
				) {
					$updates_unavailable[] = [
						'version'      => $nightly_version,
						'update_type'  => 'nightly',
						'package_url'  => 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli-nightly.phar',
						'status'       => 'unavailable',
						'requires_php' => $manifest_data->requires_php,
					];
				} else {
					$updates['nightly'] = [
						'version'      => $nightly_version,
						'update_type'  => 'nightly',
						'package_url'  => 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli-nightly.phar',
						'status'       => 'available',
						'requires_php' => isset( $manifest_data->requires_php ) ? $manifest_data->requires_php : '',
					];
				}
			}
		}

		return array_merge( $updates_unavailable, array_values( $updates ) );
	}

	/**
	 * Selects which available update to offer, enforcing the major-version boundary.
	 *
	 * By default an update must not cross a major version boundary: a major update
	 * is only offered when it has been explicitly requested via `--major`. This stops
	 * `wp cli update` from silently accepting breaking changes. When a major update
	 * is available but withheld and no within-major update is available, the user is
	 * directed to the `--major` flag.
	 *
	 * @param array<array-key, UpdateOffer> $updates       Available updates, as returned by get_updates().
	 * @param bool                          $include_major Whether a major update may be offered.
	 * @return UpdateOffer|null
	 */
	private function select_update_offer( array $updates, bool $include_major ) {
		$suppressed_major = null;
		$candidates       = [];

		foreach ( $updates as $update ) {
			if ( 'major' === $update['update_type'] && ! $include_major ) {
				if ( null === $suppressed_major && 'available' === $update['status'] ) {
					$suppressed_major = $update;
				}
				continue;
			}

			$candidates[] = $update;
		}

		/**
		 * @phpstan-var UpdateOffer|null $offer
		 */
		$offer = $this->array_find(
			$candidates,
			static function ( $update ) {
				return 'available' === $update['status'];
			}
		);

		if ( null === $offer && null !== $suppressed_major ) {
			WP_CLI::log(
				sprintf(
					'A new major version (%s) is available. Run `wp cli update --major` to update across major versions.',
					$suppressed_major['version']
				)
			);
		}

		return $offer;
	}

	/**
	 * Returns the the first element of the passed array for which the
	 * callback returns true.
	 *
	 * Polyfill for the `array_find()` function introduced in PHP 8.3.
	 *
	 * @param array<mixed> $arr      Array to search.
	 * @param callable     $callback The callback function for each element in the array.
	 * @return mixed First array element for which the callback returns true, null otherwise.
	 */
	private function array_find( $arr, $callback ) {
		if ( function_exists( '\array_find' ) ) {
			// phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.array_findFound
			return \array_find( $arr, $callback );
		}

		foreach ( $arr as $key => $value ) {
			if ( $callback( $value, $key ) ) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * Dumps the list of global parameters, as JSON or in plaintext format.
	 *
	 * ## OPTIONS
	 *
	 * [--with-values]
	 * : Display current values also.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format. Note: `var_export` is an alias for `plaintext`.
	 * ---
	 * default: json
	 * options:
	 *   - var_export
	 *   - plaintext
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Dump the list of global parameters.
	 *     $ wp cli param-dump --format=var_export
	 *     $ wp cli param-dump --format=plaintext
	 *     array (
	 *       'path' =>
	 *       array (
	 *         'runtime' => '=<path>',
	 *         'file' => '<path>',
	 *         'synopsis' => '',
	 *         'default' => NULL,
	 *         'multiple' => false,
	 *         'desc' => 'Path to the WordPress files.',
	 *       ),
	 *       'url' =>
	 *       array (
	 *
	 * @subcommand param-dump
	 *
	 * @param array<int, string>   $_          Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function param_dump( $_, $assoc_args ) {
		$spec = WP_CLI::get_configurator()->get_spec();

		if ( Utils\get_flag_value( $assoc_args, 'with-values' ) ) {
			$config = WP_CLI::get_configurator()->to_array();
			// Copy current config values to $spec.
			foreach ( $spec as $key => $value ) {
				$current = null;
				if ( isset( $config[0][ $key ] ) ) {
					$current = $config[0][ $key ];
				}
				$spec[ $key ]['current'] = $current;
			}
		}

		// `plaintext` and `var_export` are the same format under two names; accept both
		// so the format name is consistent with other commands. See
		// https://github.com/wp-cli/wp-cli/issues/4774
		$format = Utils\get_flag_value( $assoc_args, 'format' );
		if ( 'var_export' === $format || 'plaintext' === $format ) {
			var_export( $spec );
		} else {
			echo json_encode( $spec );
		}
	}

	/**
	 * Dumps the list of installed commands, as JSON.
	 *
	 * ## OPTIONS
	 *
	 * [<command>...]
	 * : Dump only a specific command or subcommand subtree.
	 *
	 * [--skip-longdesc]
	 * : Omit the long description (and repeated global parameter docs) from each command node.
	 *
	 * [--load-wordpress]
	 * : Load WordPress before dumping commands so commands registered by active plugins, mu-plugins, and themes are included.
	 *
	 * ## EXAMPLES
	 *
	 *     # Dump the list of installed commands.
	 *     $ wp cli cmd-dump
	 *     {"name":"wp","description":"Manage WordPress through the command-line.","longdesc":"\n\n## GLOBAL PARAMETERS\n\n  --path=<path>\n      Path to the WordPress files.\n\n  --ssh=<ssh>\n      Perform operation against a remote server over SSH (or a container using scheme of "docker" or "docker-compose").\n\n  --url=<url>\n      Pretend request came from given URL. In multisite, this argument is how the target site is specified. \n\n  --user=<id|login|email>\n
	 *
	 *     # Dump only the `cli` command subtree without long descriptions.
	 *     $ wp cli cmd-dump cli --skip-longdesc
	 *
	 *     # Include commands registered by plugins and themes in the current WordPress install.
	 *     $ wp cli cmd-dump --load-wordpress --skip-longdesc
	 *
	 * @subcommand cmd-dump
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function cmd_dump( $args = [], $assoc_args = [] ) {
		$runner = WP_CLI::get_runner();

		if ( Utils\get_flag_value( $assoc_args, 'load-wordpress', false ) ) {
			if ( ! defined( 'ABSPATH' ) || ! is_readable( ABSPATH . 'wp-includes/version.php' ) ) {
				$path = defined( 'ABSPATH' ) ? ABSPATH : ( getcwd() ?: '.' );
				WP_CLI::error(
					"This does not seem to be a WordPress installation.\n" .
					"The used path is: {$path}\n" .
					'Pass --path=`path/to/wordpress` or run `wp core download`.'
				);
			}

			$runner->load_wordpress();
		}

		$command = WP_CLI::get_root_command();
		if ( ! empty( $args ) ) {
			$result = $runner->find_command_to_run( $args );
			if ( is_string( $result ) ) {
				WP_CLI::error( $result );
			}
			if ( ! empty( $result[1] ) ) {
				WP_CLI::error(
					sprintf(
						"'%s' is not a registered subcommand of '%s'.",
						(string) $result[1][0],
						implode( ' ', \WP_CLI\Dispatcher\get_path( $result[0] ) )
					)
				);
			}
			$command = $result[0];
		}

		$include_longdesc = ! (bool) Utils\get_flag_value( $assoc_args, 'skip-longdesc', false );

		echo json_encode( $this->command_to_array( $command, $include_longdesc ) );
	}

	/**
	 * Generates tab completion strings.
	 *
	 * ## OPTIONS
	 *
	 * --line=<line>
	 * : The current command line to be executed.
	 *
	 * --point=<point>
	 * : The index to the current cursor position relative to the beginning of the command.
	 *
	 * ## EXAMPLES
	 *
	 *     # Generate tab completion strings.
	 *     $ wp cli completions --line='wp eva' --point=100
	 *     eval
	 *     eval-file
	 *
	 * @param array<int, string>                   $_          Positional arguments.
	 * @param array{line: string, point: int|numeric-string} $assoc_args Associative arguments.
	 * @return void
	 */
	public function completions( $_, $assoc_args ) {
		$line  = substr( $assoc_args['line'], 0, (int) $assoc_args['point'] );
		$compl = new Completions( $line );
		$compl->render();
	}

	/**
	 * Get a string representing the type of update being checked for.
	 *
	 * @param array<string, mixed> $assoc_args
	 * @return string
	 */
	private function get_update_type_str( $assoc_args ) {
		$update_type = ' ';
		foreach ( [ 'major', 'minor', 'patch' ] as $type ) {
			if ( true === Utils\get_flag_value( $assoc_args, $type ) ) {
				$update_type = ' ' . $type . ' ';
				break;
			}
		}
		return $update_type;
	}

	/**
	 * Detects if a command exists
	 *
	 * This commands checks if a command is registered with WP-CLI.
	 * If the command is found then it returns with exit status 0.
	 * If the command doesn't exist, then it will exit with status 1.
	 *
	 * ## OPTIONS
	 * <command_name>...
	 * : The command
	 *
	 * ## EXAMPLES
	 *
	 *     # The "site delete" command is registered.
	 *     $ wp cli has-command "site delete"
	 *     $ echo $?
	 *     0
	 *
	 *     # The "foo bar" command is not registered.
	 *     $ wp cli has-command "foo bar"
	 *     $ echo $?
	 *     1
	 *
	 *     # Install a WP-CLI package if not already installed
	 *     $ if ! $(wp cli has-command doctor); then wp package install wp-cli/doctor-command; fi
	 *     Installing package wp-cli/doctor-command (dev-main || dev-master || dev-trunk)
	 *     Updating /home/person/.wp-cli/packages/composer.json to require the package...
	 *     Using Composer to install the package...
	 *     ---
	 *     Success: Package installed.
	 *
	 * @subcommand has-command
	 *
	 * @when after_wp_load
	 *
	 * @param array<int, string>   $_          Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function has_command( $_, $assoc_args ) {

		// If command is input as a string, then explode it into array.
		$command = explode( ' ', implode( ' ', $_ ) );

		WP_CLI::halt( is_array( WP_CLI::get_runner()->find_command_to_run( $command ) ) ? 0 : 1 );
	}
}
