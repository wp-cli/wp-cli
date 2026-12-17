<?php
/**
 * Ultra-lightweight thin client executed under `php -n` by `bin/wp` when a
 * resident WP-CLI fork worker socket directory is present.
 *
 * Usage: php -n worker-client.php <wp-cli-root> [wp args...]
 *
 * Exits with the command's exact exit code (0..255) when handled by a worker.
 * On pre-execution fallback, re-execs `bin/wp` directly (with
 * `WP_CLI_SKIP_WORKER_CLIENT=1`) so no sentinel exit code can ever collide with
 * a command's own exit status.
 */

if ( 'cli' !== PHP_SAPI || ! isset( $argv ) || count( $argv ) < 2 ) {
	exit( 1 );
}

$wp_cli_root        = $argv[1];
$wp_cli_orig_args   = array_slice( $argv, 2 );
$wp_cli_boot_script = $wp_cli_root . '/php/boot-fs.php';
$wp_cli_argv        = array_merge( [ $wp_cli_boot_script ], $wp_cli_orig_args );

// On PHP 7.x builds where ext-json is a shared module, `php -n` omits it;
// fall back cleanly to a normal cold PHP invocation before touching any socket.
if ( function_exists( 'json_encode' ) ) {
	require_once __DIR__ . '/WP_CLI/Worker/Protocol.php';

	$wp_cli_code = \WP_CLI\Worker\Protocol::try_dispatch( $wp_cli_argv, $wp_cli_root, PHP_BINARY );
	if ( null !== $wp_cli_code ) {
		exit( $wp_cli_code );
	}
}

$wp_cli_bin_self = getenv( 'WP_CLI_BIN_SELF' );
if ( ! is_string( $wp_cli_bin_self ) || '' === $wp_cli_bin_self ) {
	$wp_cli_bin_self = $wp_cli_root . '/bin/wp';
}

$wp_cli_env                              = getenv();
$wp_cli_env['WP_CLI_SKIP_WORKER_CLIENT'] = '1';

if ( function_exists( 'pcntl_exec' ) ) {
	@pcntl_exec( '/bin/sh', array_merge( [ $wp_cli_bin_self ], $wp_cli_orig_args ), $wp_cli_env ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
}

if ( PHP_VERSION_ID >= 70400 ) {
	// PHP 7.4+ accepts an argv array directly, preserving raw argument bytes without shell escaping.
	$wp_cli_cmd = array_merge( [ '/bin/sh', $wp_cli_bin_self ], $wp_cli_orig_args );
} else {
	// Byte-preserving POSIX single-quote wrapper (avoids locale-dependent `escapeshellarg()` stripping UTF-8 under C locale).
	$wp_cli_quote = static function ( $arg ) {
		return "'" . str_replace( "'", "'\\''", (string) $arg ) . "'";
	};
	$wp_cli_cmd   = '/bin/sh ' . $wp_cli_quote( $wp_cli_bin_self );
	foreach ( $wp_cli_orig_args as $wp_cli_arg ) {
		$wp_cli_cmd .= ' ' . $wp_cli_quote( $wp_cli_arg );
	}
}
$wp_cli_pipes = [];
$wp_cli_proc  = proc_open(
	$wp_cli_cmd,
	[
		0 => STDIN,
		1 => STDOUT,
		2 => STDERR,
	],
	$wp_cli_pipes,
	null,
	$wp_cli_env
);
if ( is_resource( $wp_cli_proc ) ) {
	exit( proc_close( $wp_cli_proc ) );
}

exit( 1 );
