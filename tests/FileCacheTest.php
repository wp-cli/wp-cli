<?php

use WP_CLI\FileCache;
use WP_CLI\Loggers;
use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;

class FileCacheTest extends TestCase {
	/**
	 * Test get_root() deals with backslashed directory.
	 */
	public function testGetRoot(): void {
		$max_size = 32;
		$ttl      = 60;

		$cache_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-file-cache', true );

		$cache = new FileCache( $cache_dir, $ttl, $max_size );
		$this->assertSame( $cache_dir . '/', $cache->get_root() );
		unset( $cache );

		$cache = new FileCache( $cache_dir . '/', $ttl, $max_size );
		$this->assertSame( $cache_dir . '/', $cache->get_root() );
		unset( $cache );

		$cache = new FileCache( $cache_dir . '\\', $ttl, $max_size );
		$this->assertSame( $cache_dir . '/', $cache->get_root() );
		unset( $cache );

		rmdir( $cache_dir );
	}

	public function test_ensure_dir_exists(): void {
		$prev_logger = WP_CLI::get_logger();

		$logger = new Loggers\Execution();
		WP_CLI::set_logger( $logger );

		$max_size  = 32;
		$ttl       = 60;
		$cache_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-file-cache', true );

		$cache      = new FileCache( $cache_dir, $ttl, $max_size );
		$test_class = new ReflectionClass( $cache );
		$method     = $test_class->getMethod( 'ensure_dir_exists' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		// Cache directory should be created.
		$result = $method->invokeArgs( $cache, [ $cache_dir . '/test1' ] );
		$this->assertTrue( $result );
		$this->assertTrue( is_dir( $cache_dir . '/test1' ) );
		if ( ! Utils\is_windows() ) {
			// Assert the write bits rather than a literal mode: the exact result depends on the
			// umask, and what matters is that no other local user can write into the cache.
			$perms = fileperms( $cache_dir . '/test1' ) & 0777;
			$this->assertSame(
				0,
				$perms & 0022,
				sprintf( 'Cache directory must not be group- or world-writable, got %o.', $perms )
			);
		}

		// Try to create the same directory again. it should return true.
		$result = $method->invokeArgs( $cache, [ $cache_dir . '/test1' ] );
		$this->assertTrue( $result );

		// `chmod()` doesn't work on Windows.
		if ( ! Utils\is_windows() ) {
			// It should be failed because permission denied.
			$logger->stderr = '';
			chmod( $cache_dir . '/test1', 0000 );
			$method->invokeArgs( $cache, [ $cache_dir . '/test1/error' ] );
			$expected = "/^Warning: Failed to create directory '.+': mkdir\(\): Permission denied\.$/";
			$this->assertMatchesRegularExpression( $expected, $logger->stderr );
		}

		// It should be failed because file exists.
		$logger->stderr = '';
		file_put_contents( $cache_dir . '/test2', '' );
		$method->invokeArgs( $cache, [ $cache_dir . '/test2' ] );
		$expected = "/^Warning: Failed to create directory '.+': mkdir\(\): File exists\.$/";
		$this->assertMatchesRegularExpression( $expected, $logger->stderr );

		// Restore.
		chmod( $cache_dir . '/test1', 0755 );
		rmdir( $cache_dir . '/test1' );
		unlink( $cache_dir . '/test2' );
		rmdir( $cache_dir );
		WP_CLI::set_logger( $prev_logger );
	}

	public function test_opcache_directory_is_left_alone(): void {
		$cache_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-file-cache', true );
		$opcache   = $cache_dir . '/opcache/abc123/var/www';
		mkdir( $opcache, 0700, true );
		file_put_contents( $opcache . '/index.php.bin', str_repeat( '1', 40 ) );
		mkdir( $opcache . '/sub' );
		file_put_contents( $opcache . '/sub/index.php.bin', str_repeat( '2', 40 ) );

		$cache = new FileCache( $cache_dir, 60, 32 );
		$cache->write( 'core/index.php.bin', 'download' );

		// Files with the same name in the OPcache directory are not treated as duplicates.
		$cache->prune();
		$this->assertFileExists( $opcache . '/index.php.bin' );
		$this->assertFileExists( $opcache . '/sub/index.php.bin' );

		// They don't count towards the size limit (32 bytes, exceeded by them alone), so cleaning
		// neither evicts them nor the download.
		$cache->clean();
		$this->assertFileExists( $opcache . '/index.php.bin' );
		$this->assertFileExists( $opcache . '/sub/index.php.bin' );
		$this->assertFileExists( $cache_dir . '/core/index.php.bin' );

		// Clearing the cache leaves them alone, but removes the download.
		$cache->clear();
		$this->assertFileDoesNotExist( $cache_dir . '/core/index.php.bin' );
		$this->assertFileExists( $opcache . '/index.php.bin' );
		$this->assertFileExists( $opcache . '/sub/index.php.bin' );

		// Clean up.
		unlink( $opcache . '/sub/index.php.bin' );
		unlink( $opcache . '/index.php.bin' );
		rmdir( $opcache . '/sub' );
		rmdir( $opcache );
		rmdir( $cache_dir . '/opcache/abc123/var' );
		rmdir( $cache_dir . '/opcache/abc123' );
		rmdir( $cache_dir . '/opcache' );
		@rmdir( $cache_dir . '/core' );
		rmdir( $cache_dir );
	}

	public function test_prune_removes_old_core_downloads_with_a_locale(): void {
		$cache_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-file-cache', true );
		$cache     = new FileCache( $cache_dir, 3600, 1024 );

		$old = [
			// The version is compared as a version, so 6.9 is older than 6.10.
			'core/wordpress-6.9-en_US.zip',
			'core/wordpress-6.9-en_US.tar.gz',
			'core/wordpress-6.3-de_DE.zip',
			// A pre-release is older than its release.
			'core/wordpress-6.5-beta2-fr_FR.zip',
			'core/wordpress-6.5-RC1-fr_FR.zip',
			// Other archives downloaded by `wp core update`.
			'core/wordpress-6.4-no-content-en_US.zip',
			'core/wordpress-6.4-new-bundled-en_US.zip',
			'core/wordpress-6.4.1-partial-0-en_US.zip',
			'core/wordpress-6.4.1-rollback-0-en_US.zip',
		];

		// The newest of each locale, archive type and file type.
		$kept = [
			'core/wordpress-6.10-en_US.zip',
			'core/wordpress-6.10-en_US.tar.gz',
			'core/wordpress-6.4-de_DE.zip',
			'core/wordpress-6.2-de_DE_formal.zip',
			'core/wordpress-6.1-ckb.zip',
			'core/wordpress-6.5-fr_FR.zip',
			'core/wordpress-6.5-no-content-en_US.zip',
			'core/wordpress-6.5-new-bundled-en_US.zip',
			'core/wordpress-6.4.2-partial-0-en_US.zip',
			'core/wordpress-6.4.2-partial-1-en_US.zip',
			'core/wordpress-6.4.2-rollback-0-en_US.zip',
			// A file without a version is not a version of the downloads above.
			'misc/wordpress-en_US.zip',
		];

		foreach ( array_merge( $old, $kept ) as $key ) {
			$cache->write( $key, 'download' );
		}

		// Make the old files the most recently modified, so that only the version can decide.
		foreach ( $kept as $key ) {
			touch( $cache_dir . '/' . $key, time() - 60 );
		}

		$cache->prune();

		foreach ( $old as $key ) {
			$this->assertFileDoesNotExist( $cache_dir . '/' . $key );
		}
		foreach ( $kept as $key ) {
			$this->assertFileExists( $cache_dir . '/' . $key );
		}

		// Clean up.
		$cache->clear();
		rmdir( $cache_dir . '/core' );
		rmdir( $cache_dir . '/misc' );
		rmdir( $cache_dir );
	}

	public function test_export(): void {
		$max_size   = 32;
		$ttl        = 60;
		$cache_dir  = Utils\get_temp_dir() . uniqid( 'wp-cli-test-file-cache', true );
		$target_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-file-cache-export/nonexistant-subdirectory', true );
		$target     = $target_dir . '/foo';
		$key        = 'foo';
		$contents   = 'bar';
		$cache      = new FileCache( $cache_dir, $ttl, $max_size );

		// Assert subdirectory is created.
		$cache->write( $key, $contents );
		$cache->export( $key, $target );
		$this->assertEquals( $contents, file_get_contents( $target ) );

		// Clean up.
		$cache->clear();
		unlink( $target );
		rmdir( $target_dir );
	}

	public function test_import(): void {
		$max_size  = 32;
		$ttl       = 60;
		$cache_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-file-cache', true );
		$cache     = new FileCache( $cache_dir, $ttl, $max_size );

		$tmp_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-file-cache-import', true );
		mkdir( $tmp_dir );

		// "$group/$slug-$version.$ext";
		$key              = 'plugin/my-fixture-plugin-1.0.0.zip';
		$fixture_filepath = $tmp_dir . '/my-downloaded-fixture-plugin-1.0.0.zip';

		$zip = new ZipArchive();
		$zip->open( $fixture_filepath, ZipArchive::CREATE );
		$zip->addFile( __FILE__ );
		$zip->close();

		$result = $cache->import( $key, $fixture_filepath );

		// Assert file is imported.
		$this->assertTrue( $result );
		$this->assertFileExists( "{$cache_dir}/{$key}" );

		// Clean up.
		$cache->clear();
		unlink( $fixture_filepath );
		rmdir( $tmp_dir );
	}

	/**
	 * @see https://github.com/wp-cli/wp-cli/pull/5947
	 */
	public function test_import_do_not_use_cache_file_cannot_be_read(): void {
		// `chmod()` doesn't work on Windows.
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'chmod() does not restrict file read access on Windows.' );
		}

		$max_size  = 32;
		$ttl       = 60;
		$cache_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-file-cache', true );
		$cache     = new FileCache( $cache_dir, $ttl, $max_size );

		$tmp_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-file-cache-import', true );
		mkdir( $tmp_dir );

		$key              = 'plugin/my-fixture-plugin-1.0.0.zip';
		$fixture_filepath = $tmp_dir . '/my-bad-permissions-fixture-plugin-1.0.0.zip';

		$zip = new ZipArchive();
		$zip->open( $fixture_filepath, ZipArchive::CREATE );
		$zip->addFile( __FILE__ );
		$zip->close();

		chmod( $fixture_filepath, 0000 );

		// "Warning: copy(-.): Failed to open stream: Permission denied".
		$error = null;
		set_error_handler(
			// @phpstan-ignore argument.type
			function ( int $errno, string $errstr ) use ( &$error ) {
				$error = $errstr;
			}
		);

		$result = $cache->import( $key, $fixture_filepath );

		restore_error_handler();

		$this->assertNull( $error );
		$this->assertFalse( $result );

		// Clean up.
		$cache->clear();
		unlink( $fixture_filepath );
		rmdir( $tmp_dir );
	}

	/**
	 * Windows filenames cannot end in periods.
	 *
	 * @covers \WP_CLI\FileCache::validate_key
	 *
	 * @see https://github.com/wp-cli/wp-cli/pull/5947
	 * @see https://learn.microsoft.com/en-us/windows/win32/fileio/naming-a-file#naming-conventions
	 */
	public function test_validate_key_ending_in_period(): void {
		$max_size  = 32;
		$ttl       = 60;
		$cache_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-file-cache', true );
		$cache     = new FileCache( $cache_dir, $ttl, $max_size );

		$key = 'plugin/advanced-sidebar-menu-pro-9.5.7.';

		$reflection = new ReflectionClass( $cache );

		$method = $reflection->getMethod( 'validate_key' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		$result = $method->invoke( $cache, $key );

		$this->assertIsString( $result );
		$this->assertStringEndsNotWith( '.', $result );
		$this->assertSame( 'plugin/advanced-sidebar-menu-pro-9.5.7', $result );
	}
	public function test_validate_key_traversal(): void {
		$max_size  = 32;
		$ttl       = 60;
		$cache_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-file-cache', true );
		$cache     = new FileCache( $cache_dir, $ttl, $max_size );

		$reflection = new ReflectionClass( $cache );
		$method     = $reflection->getMethod( 'validate_key' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		// Test traversal with '..'
		$key    = 'plugin/../../etc/passwd';
		$result = $method->invoke( $cache, $key );
		$this->assertSame( 'plugin/-/-/etc/passwd', $result );

		// Test traversal with URL
		$key    = 'http://example.com/../../etc/passwd';
		$result = $method->invoke( $cache, $key );
		$this->assertSame( 'misc/http-example.com/-/-/etc/passwd', $result );

		// Test traversal with '.'
		$key    = 'plugin/./etc/passwd';
		$result = $method->invoke( $cache, $key );
		$this->assertSame( 'plugin/-/etc/passwd', $result );

		// Test multiple dots (should be allowed if not traversal)
		$key    = 'plugin/.../etc/passwd';
		$result = $method->invoke( $cache, $key );
		$this->assertSame( 'plugin/.../etc/passwd', $result );
	}
}
