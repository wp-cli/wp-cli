<?php

namespace WP_CLI\Tests;

use WP_CLI\Worker\Protocol;

/**
 * Unit tests for WP_CLI\Worker\Protocol parsing, eligibility, security, framing, and socket naming.
 */
final class WorkerProtocolTest extends TestCase {

	/**
	 * Temporary directory simulating a WordPress root for context parsing tests.
	 *
	 * @var string
	 */
	private $tmp_wp_dir = '';

	protected function setUp(): void {
		parent::setUp();
		$this->tmp_wp_dir = sys_get_temp_dir() . '/wp-cli-worker-proto-test-' . uniqid( '', true );
		mkdir( $this->tmp_wp_dir . '/wp-includes', 0755, true );
		file_put_contents( $this->tmp_wp_dir . '/wp-includes/version.php', "<?php \$wp_version = '6.8';\n" );
		file_put_contents( $this->tmp_wp_dir . '/wp-config.php', "<?php // config\n" );
	}

	protected function tearDown(): void {
		if ( '' !== $this->tmp_wp_dir && is_dir( $this->tmp_wp_dir ) ) {
			@unlink( $this->tmp_wp_dir . '/wp-includes/version.php' );
			@rmdir( $this->tmp_wp_dir . '/wp-includes' );
			@unlink( $this->tmp_wp_dir . '/wp-config.php' );
			@unlink( $this->tmp_wp_dir . '/wp-config-alt.php' );
			@unlink( $this->tmp_wp_dir . '/wp-cli.yml' );
			@rmdir( $this->tmp_wp_dir );
		}
		parent::tearDown();
	}

	public function testEligibleAndIsolatedCommands(): void {
		$this->assertTrue( Protocol::is_eligible_command( [ 'post', 'list' ] ) );
		$this->assertTrue( Protocol::is_eligible_command( [ 'option', 'get', 'blogname' ] ) );
		$this->assertTrue( Protocol::is_eligible_command( [ 'core', 'version' ] ) );
		$this->assertTrue( Protocol::is_eligible_command( [ 'cron', 'event', 'list' ] ) );

		$this->assertFalse( Protocol::is_eligible_command( [] ) );
		$this->assertFalse( Protocol::is_eligible_command( [ 'db', 'query' ] ) );
		$this->assertFalse( Protocol::is_eligible_command( [ 'eval', 'echo 1;' ] ) );
		$this->assertFalse( Protocol::is_eligible_command( [ 'core', 'update' ] ) );
		$this->assertFalse( Protocol::is_eligible_command( [ 'config', 'set' ] ) );
		$this->assertFalse( Protocol::is_eligible_command( [ 'checksum', 'core' ] ) );
		$this->assertFalse( Protocol::is_eligible_command( [ 'cron', 'event', 'run', '--due-now' ] ) );
		$this->assertFalse( Protocol::is_eligible_command( [ 'post', 'edit', '1' ] ) );
	}

	public function testMutatingBootCommands(): void {
		$this->assertTrue( Protocol::is_mutating_boot_command( [ 'search-replace', 'a', 'b' ] ) );
		$this->assertTrue( Protocol::is_mutating_boot_command( [ 'plugin', 'activate', 'foo' ] ) );
		$this->assertTrue( Protocol::is_mutating_boot_command( [ 'theme', 'activate', 'bar' ] ) );
		$this->assertTrue( Protocol::is_mutating_boot_command( [ 'rewrite', 'flush' ] ) );

		$this->assertFalse( Protocol::is_mutating_boot_command( [ 'option', 'update', 'my_opt', '1' ] ) );
		$this->assertFalse( Protocol::is_mutating_boot_command( [ 'plugin', 'list' ] ) );
		$this->assertFalse( Protocol::is_mutating_boot_command( [ 'post', 'delete', '1' ] ) );
	}

	public function testDeduceContextMatchesAutoAndAdminPages(): void {
		$this->assertSame( 'cli', Protocol::deduce_context( [ 'post', 'list' ] ) );
		$this->assertSame( 'admin:plugins', Protocol::deduce_context( [ 'plugin', 'list' ] ) );
		$this->assertSame( 'admin:themes', Protocol::deduce_context( [ 'theme', 'list' ] ) );
		$this->assertSame( 'admin', Protocol::deduce_context( [ 'post', 'list' ], 'admin' ) );
		$this->assertSame( 'admin:plugins', Protocol::deduce_context( [ 'plugin', 'list' ], 'admin' ) );
		$this->assertSame( 'cli', Protocol::deduce_context( [ 'plugin', 'list' ], 'cli' ) );
		$this->assertNull( Protocol::deduce_context( [ 'post', 'list' ], 'frontend' ) );
	}

	public function testParseCliContextIdentityPrecedenceAndDisqualifyingFlags(): void {
		$prev_enable  = getenv( 'WP_CLI_ENABLE_WORKER' );
		$prev_disable = getenv( 'WP_CLI_DISABLE_WORKER' );
		$prev_cfg     = getenv( 'WP_CONFIG_PATH' );
		putenv( 'WP_CLI_ENABLE_WORKER' );
		putenv( 'WP_CLI_DISABLE_WORKER' );
		putenv( 'WP_CONFIG_PATH' );

		try {
			// Worker is opt-in: disabled by default when WP_CLI_ENABLE_WORKER is unset.
			$this->assertTrue( Protocol::is_disabled_by_env() );
			$this->assertNull(
				Protocol::parse_cli_context(
					[ 'wp', 'post', 'list' ],
					$this->tmp_wp_dir,
					'/opt/wp-cli',
					'/usr/bin/php'
				)
			);

			putenv( 'WP_CLI_ENABLE_WORKER=1' );
			$this->assertFalse( Protocol::is_disabled_by_env() );

			$ctx_anon  = Protocol::parse_cli_context(
				[ 'wp', 'post', 'list', '--post_type=post', '--format=ids' ],
				$this->tmp_wp_dir,
				'/opt/wp-cli',
				'/usr/bin/php'
			);
			$ctx_admin = Protocol::parse_cli_context(
				[ 'wp', 'post', 'list', '--post_type=post', '--format=ids', '--user=admin' ],
				$this->tmp_wp_dir,
				'/opt/wp-cli',
				'/usr/bin/php'
			);
			$ctx_debug = Protocol::parse_cli_context(
				[ 'wp', 'post', 'list', '--post_type=post', '--format=ids', '--debug' ],
				$this->tmp_wp_dir,
				'/opt/wp-cli',
				'/usr/bin/php'
			);

			$this->assertIsArray( $ctx_anon );
			$this->assertIsArray( $ctx_admin );
			$this->assertIsArray( $ctx_debug );
			$this->assertSame( [ 'post', 'list' ], $ctx_admin['pos_args'] );
			$this->assertSame( 'cli', $ctx_admin['context'] );
			$this->assertSame( 'admin', $ctx_admin['user'] );
			$this->assertSame( realpath( $this->tmp_wp_dir ), $ctx_admin['wp_root'] );

			// Different --user and --debug values must produce distinct worker sockets.
			$this->assertNotSame(
				Protocol::socket_path( '/tmp/w', $ctx_anon ),
				Protocol::socket_path( '/tmp/w', $ctx_admin )
			);
			$this->assertNotSame(
				Protocol::socket_path( '/tmp/w', $ctx_anon ),
				Protocol::socket_path( '/tmp/w', $ctx_debug )
			);

			// --blog takes precedence over --url regardless of flag order.
			$ctx_blog = Protocol::parse_cli_context(
				[ 'wp', '--blog=sub.example.com', '--url=main.example.com', 'option', 'get', 'blogname' ],
				$this->tmp_wp_dir,
				'/opt/wp-cli',
				'/usr/bin/php'
			);
			$this->assertIsArray( $ctx_blog );
			$this->assertSame( 'sub.example.com', $ctx_blog['url'] );

			// WP_CONFIG_PATH overrides auto-detected wp-config.php.
			$alt_cfg = $this->tmp_wp_dir . '/wp-config-alt.php';
			file_put_contents( $alt_cfg, "<?php // alt\n" );
			putenv( 'WP_CONFIG_PATH=' . $alt_cfg );
			$ctx_alt = Protocol::parse_cli_context(
				[ 'wp', 'option', 'get', 'blogname' ],
				$this->tmp_wp_dir,
				'/opt/wp-cli',
				'/usr/bin/php'
			);
			$this->assertIsArray( $ctx_alt );
			$this->assertSame( realpath( $alt_cfg ), $ctx_alt['wp_config'] );
			$this->assertNotSame(
				Protocol::socket_path( '/tmp/w', $ctx_anon ),
				Protocol::socket_path( '/tmp/w', $ctx_alt )
			);
			putenv( 'WP_CONFIG_PATH' );

			// Disqualifying flags return null.
			$this->assertNull(
				Protocol::parse_cli_context(
					[ 'wp', '--require=foo.php', 'post', 'list' ],
					$this->tmp_wp_dir,
					'/opt/wp-cli',
					'/usr/bin/php'
				)
			);
			$this->assertNull(
				Protocol::parse_cli_context(
					[ 'wp', '@prod', 'post', 'list' ],
					$this->tmp_wp_dir,
					'/opt/wp-cli',
					'/usr/bin/php'
				)
			);
			$this->assertNull(
				Protocol::parse_cli_context(
					[ 'wp', 'post', 'create', '-' ],
					$this->tmp_wp_dir,
					'/opt/wp-cli',
					'/usr/bin/php'
				)
			);
		} finally {
			if ( false === $prev_enable ) {
				putenv( 'WP_CLI_ENABLE_WORKER' );
			} else {
				putenv( 'WP_CLI_ENABLE_WORKER=' . $prev_enable );
			}
			if ( false === $prev_disable ) {
				putenv( 'WP_CLI_DISABLE_WORKER' );
			} else {
				putenv( 'WP_CLI_DISABLE_WORKER=' . $prev_disable );
			}
			if ( false === $prev_cfg ) {
				putenv( 'WP_CONFIG_PATH' );
			} else {
				putenv( 'WP_CONFIG_PATH=' . $prev_cfg );
			}
		}
	}

	public function testVerifySecureWorkerDirRejectsWorldWritableAndSymlinks(): void {
		$base = sys_get_temp_dir() . '/wp-cli-sec-test-' . uniqid( '', true );
		mkdir( $base, 0700, true );
		$link = $base . '-link';
		symlink( $base, $link );

		try {
			$this->assertTrue( Protocol::verify_secure_worker_dir( $base ) );
			$this->assertFalse( Protocol::verify_secure_worker_dir( $link ) );

			chmod( $base, 0755 );
			$this->assertFalse( Protocol::verify_secure_worker_dir( $base ) );

			chmod( $base, 0700 );
			$this->assertTrue( Protocol::verify_secure_worker_dir( $base ) );
		} finally {
			@unlink( $link );
			@rmdir( $base );
		}
	}

	public function testWorkerDirRespectsUnixPathMax(): void {
		$prev = getenv( 'WP_CLI_WORKER_DIR' );

		try {
			$long_dir = '/tmp/' . str_repeat( 'a', 90 );
			putenv( 'WP_CLI_WORKER_DIR=' . $long_dir );

			$resolved = Protocol::get_worker_dir();
			$this->assertLessThanOrEqual( 68, strlen( $resolved ) );
			$this->assertStringStartsWith( '/tmp/wpcw-', $resolved );

			$short_dir = '/tmp/wpc-short';
			putenv( 'WP_CLI_WORKER_DIR=' . $short_dir );
			$this->assertSame( $short_dir, Protocol::get_worker_dir() );
		} finally {
			if ( false === $prev ) {
				putenv( 'WP_CLI_WORKER_DIR' );
			} else {
				putenv( 'WP_CLI_WORKER_DIR=' . $prev );
			}
		}
	}

	public function testBinaryFrameRoundTrip(): void {
		$stream = fopen( 'php://memory', 'r+' );
		$this->assertIsResource( $stream );

		$this->assertTrue( Protocol::write_frame( $stream, Protocol::FRAME_ACCEPTED ) );
		$this->assertTrue( Protocol::write_frame( $stream, Protocol::FRAME_STDOUT, 'hello world' ) );
		$this->assertTrue( Protocol::write_frame( $stream, Protocol::FRAME_EXIT, pack( 'N', 42 ) ) );

		rewind( $stream );

		$frame0 = Protocol::read_frame( $stream );
		$this->assertSame( [ Protocol::FRAME_ACCEPTED, '' ], $frame0 );

		$frame1 = Protocol::read_frame( $stream );
		$this->assertSame( [ Protocol::FRAME_STDOUT, 'hello world' ], $frame1 );

		$frame2 = Protocol::read_frame( $stream );
		$this->assertIsArray( $frame2 );
		$this->assertSame( Protocol::FRAME_EXIT, $frame2[0] );
		$unpacked = unpack( 'Ncode', $frame2[1] );
		$this->assertIsArray( $unpacked );
		$this->assertSame( 42, $unpacked['code'] );

		$this->assertNull( Protocol::read_frame( $stream ) );

		fclose( $stream );
	}

	public function testConfigSignatureSkipsQuotedAndUnquotedInherit(): void {
		$prev_enable  = getenv( 'WP_CLI_ENABLE_WORKER' );
		$prev_disable = getenv( 'WP_CLI_DISABLE_WORKER' );
		putenv( 'WP_CLI_ENABLE_WORKER=1' );
		putenv( 'WP_CLI_DISABLE_WORKER' );

		try {
			$yml = $this->tmp_wp_dir . '/wp-cli.yml';

			// Ordinary config file is eligible.
			file_put_contents( $yml, "quiet: true\n" );
			$this->assertIsArray(
				Protocol::parse_cli_context(
					[ 'wp', 'option', 'get', 'blogname' ],
					$this->tmp_wp_dir,
					'/opt/wp-cli',
					'/usr/bin/php'
				)
			);

			// Unquoted, single-quoted, and double-quoted `inherit:` keys must all bypass the worker.
			$inherit_variants = [
				"_:\n  inherit: base.yml\n",
				"_:\n  'inherit': base.yml\n",
				"_:\n  \"inherit\": base.yml\n",
			];
			foreach ( $inherit_variants as $yaml_body ) {
				file_put_contents( $yml, $yaml_body );
				$this->assertNull(
					Protocol::parse_cli_context(
						[ 'wp', 'option', 'get', 'blogname' ],
						$this->tmp_wp_dir,
						'/opt/wp-cli',
						'/usr/bin/php'
					),
					'Expected worker bypass for YAML: ' . trim( $yaml_body )
				);
			}
		} finally {
			if ( false === $prev_enable ) {
				putenv( 'WP_CLI_ENABLE_WORKER' );
			} else {
				putenv( 'WP_CLI_ENABLE_WORKER=' . $prev_enable );
			}
			if ( false === $prev_disable ) {
				putenv( 'WP_CLI_DISABLE_WORKER' );
			} else {
				putenv( 'WP_CLI_DISABLE_WORKER=' . $prev_disable );
			}
		}
	}

	public function testSiteGenerationReadBumpAndSymlinkRejection(): void {
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			$this->markTestSkipped( 'Unix permissions test only.' );
		}

		$dir = sys_get_temp_dir() . '/wp-cli-gen-test-' . uniqid( '', true );
		mkdir( $dir, 0700, true );
		$site_hash = 'deadbeef12345678';
		$gen_path  = $dir . '/' . $site_hash . '.gen';

		try {
			$initial = Protocol::read_site_generation( $dir, $site_hash );
			$this->assertSame( '0', $initial );

			$bumped_first = Protocol::bump_site_generation( $dir, $site_hash );
			$this->assertTrue( $bumped_first );

			$first = Protocol::read_site_generation( $dir, $site_hash );
			$this->assertNotSame( '0', $first );

			$bumped_second = Protocol::bump_site_generation( $dir, $site_hash );
			$this->assertTrue( $bumped_second );

			$second = Protocol::read_site_generation( $dir, $site_hash );
			$this->assertNotSame( '0', $second );
			$this->assertNotSame( $first, $second );

			// Symlinked generation file must be rejected.
			@unlink( $gen_path );
			symlink( '/etc/hosts', $gen_path );
			$symlink_read = Protocol::read_site_generation( $dir, $site_hash );
			$this->assertSame( '0', $symlink_read );
			$symlink_bump = Protocol::bump_site_generation( $dir, $site_hash );
			$this->assertFalse( $symlink_bump );
		} finally {
			@unlink( $gen_path );
			@rmdir( $dir );
		}
	}

	public function testWorkerClientFallbackPreservesUtf8AndQuotesUnderCLocale(): void {
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			$this->markTestSkipped( 'POSIX shell fallback test only.' );
		}

		$probe = sys_get_temp_dir() . '/wp-cli-probe-' . uniqid( '', true ) . '.sh';
		file_put_contents( $probe, "#!/bin/sh\nfor a in \"\$@\"; do printf '%s\\n' \"\$a\"; done\n" );
		chmod( $probe, 0700 );

		$test_args = [
			'café-日本語',
			"it's \"quoted\" \$HOME",
			'--post_title=Über \'test\'',
		];

		try {
			$wp_cli_root   = dirname( __DIR__ );
			$worker_client = $wp_cli_root . '/php/worker-client.php';
			$env           = getenv();
			$env['LC_ALL'] = 'C';
			unset( $env['WP_CLI_ENABLE_WORKER'] );
			$env['WP_CLI_BIN_SELF'] = $probe;

			$cmd = array_merge( [ PHP_BINARY, '-n', $worker_client, $wp_cli_root ], $test_args );
			// Test both PHP 7.4+ argv-array fallback (direct worker-client.php invocation)
			// and the POSIX single-quote wrapper used on PHP 7.2-7.3.
			$pipes = [];
			$proc  = proc_open(
				PHP_VERSION_ID >= 70400 ? $cmd : implode(
					' ',
					array_map(
						static function ( $a ) {
							return "'" . str_replace( "'", "'\\''", $a ) . "'";
						},
						$cmd
					)
				),
				[
					0 => [ 'pipe', 'r' ],
					1 => [ 'pipe', 'w' ],
					2 => [ 'pipe', 'w' ],
				],
				$pipes,
				null,
				$env
			);
			$this->assertIsResource( $proc );
			fclose( $pipes[0] );
			$stdout = stream_get_contents( $pipes[1] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			$code = proc_close( $proc );

			$this->assertSame( 0, $code );
			$this->assertSame( implode( "\n", $test_args ) . "\n", $stdout );

			// Also explicitly verify the PHP 7.2-7.3 POSIX single-quote wrapper under LC_ALL=C.
			$quote  = static function ( $arg ) {
				return "'" . str_replace( "'", "'\\''", (string) $arg ) . "'";
			};
			$sh_cmd = '/bin/sh ' . $quote( $probe );
			foreach ( $test_args as $arg ) {
				$sh_cmd .= ' ' . $quote( $arg );
			}
			$sh_pipes = [];
			$sh_proc  = proc_open(
				$sh_cmd,
				[
					0 => [ 'pipe', 'r' ],
					1 => [ 'pipe', 'w' ],
					2 => [ 'pipe', 'w' ],
				],
				$sh_pipes,
				null,
				$env
			);
			$this->assertIsResource( $sh_proc );
			fclose( $sh_pipes[0] );
			$sh_out = stream_get_contents( $sh_pipes[1] );
			fclose( $sh_pipes[1] );
			fclose( $sh_pipes[2] );
			$sh_code = proc_close( $sh_proc );

			$this->assertSame( 0, $sh_code );
			$this->assertSame( implode( "\n", $test_args ) . "\n", $sh_out );
		} finally {
			@unlink( $probe );
		}
	}
}
