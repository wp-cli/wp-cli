<?php

use WP_CLI\ExitException;
use WP_CLI\Loggers;
use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;
use PHPUnit\Framework\Attributes\DataProvider;

class UtilsTest extends TestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		WP_CLI::get_runner()->init_config();
	}

	public function testIncrementVersion(): void {
		// Keyword increments.
		$this->assertSame(
			'1.2.3-pre',
			Utils\increment_version( '1.2.3-pre', 'same' )
		);

		$this->assertSame(
			'1.2.4',
			Utils\increment_version( '1.2.3-pre', 'patch' )
		);

		$this->assertSame(
			'1.3.0',
			Utils\increment_version( '1.2.3-pre', 'minor' )
		);

		$this->assertSame(
			'2.0.0',
			Utils\increment_version( '1.2.3-pre', 'major' )
		);

		// Custom version string.
		$this->assertSame(
			'4.5.6-alpha1',
			Utils\increment_version( '1.2.3-pre', '4.5.6-alpha1' )
		);
	}

	public function testGetSemVer(): void {
		$original_version = '0.19.1';
		$this->assertSame( '', Utils\get_named_sem_ver( '0.18.0', $original_version ) );
		$this->assertSame( '', Utils\get_named_sem_ver( '0.19.1', $original_version ) );
		$this->assertSame( '', Utils\get_named_sem_ver( 'nonsense', $original_version ) );
		$this->assertSame( '', Utils\get_named_sem_ver( '0.18.1-beta3', $original_version ) );
		$this->assertSame( '', Utils\get_named_sem_ver( '0.19.1-dev1', $original_version ) );
		$this->assertSame( '', Utils\get_named_sem_ver( '0.19.1-beta3', $original_version ) );
		$this->assertSame( '', Utils\get_named_sem_ver( '0.19.2-dev1', $original_version ) ); // -dev suffix not accepted by SemVer.
		$this->assertSame( 'patch', Utils\get_named_sem_ver( '0.19.2-beta3', $original_version ) );
		$this->assertSame( 'patch', Utils\get_named_sem_ver( '0.19.2', $original_version ) );
		$this->assertSame( 'minor', Utils\get_named_sem_ver( '0.20.0', $original_version ) );
		$this->assertSame( 'minor', Utils\get_named_sem_ver( '0.20.3', $original_version ) );
		$this->assertSame( 'major', Utils\get_named_sem_ver( '1.0.0', $original_version ) );
		$this->assertSame( 'major', Utils\get_named_sem_ver( '1.1.1', $original_version ) );
	}

	public function testGetSemVerWP(): void {
		$original_version = '3.0';
		$this->assertSame( '', Utils\get_named_sem_ver( '2.8', $original_version ) );
		$this->assertSame( '', Utils\get_named_sem_ver( '2.9.1', $original_version ) );
		$this->assertSame( '', Utils\get_named_sem_ver( 'nonsense', $original_version ) );
		$this->assertSame( '', Utils\get_named_sem_ver( '2.0-beta3', $original_version ) );
		$this->assertSame( '', Utils\get_named_sem_ver( '3.0-dev1', $original_version ) );
		$this->assertSame( '', Utils\get_named_sem_ver( '3.0-beta3', $original_version ) );
		$this->assertSame( '', Utils\get_named_sem_ver( '3.0.1-dev1', $original_version ) ); // -dev suffix not accepted by SemVer.
		$this->assertSame( 'patch', Utils\get_named_sem_ver( '3.0.1-beta3', $original_version ) );
		$this->assertSame( 'patch', Utils\get_named_sem_ver( '3.0.1', $original_version ) );
		$this->assertSame( 'minor', Utils\get_named_sem_ver( '3.1-beta3', $original_version ) );
		$this->assertSame( 'minor', Utils\get_named_sem_ver( '3.1', $original_version ) );
		$this->assertSame( 'minor', Utils\get_named_sem_ver( '3.1.1', $original_version ) );
		$this->assertSame( 'major', Utils\get_named_sem_ver( '4.0', $original_version ) );
		$this->assertSame( 'major', Utils\get_named_sem_ver( '4.1.1', $original_version ) );
	}

	public function testParseSSHUrl(): void {
		$testcase = 'foo';
		$this->assertEquals( [ 'host' => 'foo' ], Utils\parse_ssh_url( $testcase ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'foo', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		$testcase = 'foo.com';
		$this->assertEquals( [ 'host' => 'foo.com' ], Utils\parse_ssh_url( $testcase ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'foo.com', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		$testcase = 'foo.com:2222';
		$expected = [
			'host' => 'foo.com',
			'port' => 2222,
		];
		$this->assertEquals( $expected, Utils\parse_ssh_url( $testcase ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'foo.com', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertSame( '2222', Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		$testcase = 'foo.com:2222/path/to/dir';
		$expected = [
			'host' => 'foo.com',
			'port' => 2222,
			'path' => '/path/to/dir',
		];
		$this->assertEquals( $expected, Utils\parse_ssh_url( $testcase ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'foo.com', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertSame( '2222', Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertSame( '/path/to/dir', Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		$testcase = 'foo.com~/path/to/dir';
		$expected = [
			'host' => 'foo.com',
			'path' => '~/path/to/dir',
		];
		$this->assertEquals( $expected, Utils\parse_ssh_url( $testcase ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'foo.com', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertSame( '~/path/to/dir', Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		// No host.
		$testcase = '~/path/to/dir';
		$this->assertEquals( [], Utils\parse_ssh_url( $testcase ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		// Host and path, no port, with scp notation.
		$testcase = 'foo.com:~/path/to/dir';
		$this->assertEquals( $expected, Utils\parse_ssh_url( $testcase ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'foo.com', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertSame( '~/path/to/dir', Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		$testcase = 'foo.com:2222~/path/to/dir';
		$expected = [
			'host' => 'foo.com',
			'path' => '~/path/to/dir',
			'port' => '2222',
		];
		$this->assertEquals( $expected, Utils\parse_ssh_url( $testcase ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'foo.com', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertSame( '2222', Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertSame( '~/path/to/dir', Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		// Explicit scheme, user, host, path, no port.
		$testcase = 'ssh:bar@foo.com:~/path/to/dir';
		$expected = [
			'scheme' => 'ssh',
			'user'   => 'bar',
			'host'   => 'foo.com',
			'path'   => '~/path/to/dir',
		];
		$this->assertEquals( $expected, Utils\parse_ssh_url( $testcase ) );
		$this->assertSame( 'ssh', Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertSame( 'bar', Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'foo.com', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertSame( '~/path/to/dir', Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		// Container scheme
		$testcase = 'docker:wordpress';
		$expected = [
			'scheme' => 'docker',
			'host'   => 'wordpress',
		];
		$this->assertEquals( $expected, Utils\parse_ssh_url( $testcase ) );
		$this->assertSame( 'docker', Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'wordpress', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		// Container scheme with user, and host.
		$testcase = 'docker:bar@wordpress';
		$expected = [
			'scheme' => 'docker',
			'user'   => 'bar',
			'host'   => 'wordpress',
		];
		$this->assertEquals( $expected, Utils\parse_ssh_url( $testcase ) );

		$this->assertSame( 'docker', Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertSame( 'bar', Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'wordpress', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		// Host or user starting with a hyphen (option injection prevention parsed as-is).
		$testcase = '-oProxyCommand=id';
		$this->assertEquals( [ 'host' => '-oProxyCommand=id' ], Utils\parse_ssh_url( $testcase ) );
		$this->assertSame( '-oProxyCommand=id', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );

		$testcase = 'user@-oProxyCommand=id';
		$this->assertEquals( [ 'user' => 'user', 'host' => '-oProxyCommand=id' ], Utils\parse_ssh_url( $testcase ) );
		$this->assertSame( '-oProxyCommand=id', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );

		$testcase = '-user@foo.com';
		$this->assertEquals( [ 'user' => '-user', 'host' => 'foo.com' ], Utils\parse_ssh_url( $testcase ) );
		$this->assertSame( '-user', Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );

		// Container scheme with user, host, and path.
		$testcase = 'docker-compose:bar@wordpress:~/path/to/dir';
		$expected = [
			'scheme' => 'docker-compose',
			'user'   => 'bar',
			'host'   => 'wordpress',
			'path'   => '~/path/to/dir',
		];
		$this->assertEquals( $expected, Utils\parse_ssh_url( $testcase ) );
		$this->assertSame( 'docker-compose', Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertSame( 'bar', Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'wordpress', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertSame( '~/path/to/dir', Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		// Container scheme with user, host, and path.
		$testcase = 'docker-compose-run:bar@wordpress:~/path/to/dir';
		$expected = [
			'scheme' => 'docker-compose-run',
			'user'   => 'bar',
			'host'   => 'wordpress',
			'path'   => '~/path/to/dir',
		];
		$this->assertEquals( $expected, Utils\parse_ssh_url( $testcase ) );
		$this->assertSame( 'docker-compose-run', Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertSame( 'bar', Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'wordpress', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertSame( '~/path/to/dir', Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		// Vagrant scheme.
		$testcase = 'vagrant:default';
		$expected = [
			'scheme' => 'vagrant',
			'host'   => 'default',
		];
		$this->assertEquals( $expected, Utils\parse_ssh_url( $testcase ) );
		$this->assertSame( 'vagrant', Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( 'default', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		// Vagrant scheme.
		$testcase = 'vagrant:/var/www/html';
		$expected = [
			'scheme' => 'vagrant',
			'host'   => '',
			'path'   => '/var/www/html',
		];
		$this->assertEquals( $expected, Utils\parse_ssh_url( $testcase ) );
		$this->assertSame( 'vagrant', Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertSame( '', Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertNull( Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertSame( '/var/www/html', Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );

		// Unsupported scheme, should not match.
		$testcase = 'foo:bar';
		$this->assertEquals( [], Utils\parse_ssh_url( $testcase ) );
		$this->assertEquals( null, Utils\parse_ssh_url( $testcase, PHP_URL_SCHEME ) );
		$this->assertEquals( null, Utils\parse_ssh_url( $testcase, PHP_URL_USER ) );
		$this->assertEquals( null, Utils\parse_ssh_url( $testcase, PHP_URL_HOST ) );
		$this->assertEquals( null, Utils\parse_ssh_url( $testcase, PHP_URL_PORT ) );
		$this->assertEquals( null, Utils\parse_ssh_url( $testcase, PHP_URL_PATH ) );
	}

	/**
	 * @return array<int, array{0: array<int, string>, 1: string}>
	 */
	public static function parseStrToArgvData() {
		return [
			[ [], '' ],
			[ [ 'option', 'get', 'home' ], 'option get home' ],
			[ [ 'core', 'download', '--path=/var/www/' ], 'core download --path=/var/www/' ],
			[ [ 'eval', 'echo wp_get_current_user()->user_login;' ], 'eval "echo wp_get_current_user()->user_login;"' ],
			[ [ 'post', 'create', '--post_title=Hello world!' ], 'post create --post_title="Hello world!"' ],
			[ [ 'post', 'create', '--post_title=Mixed "quotes are working" hopefully' ], 'post create --post_title=\'Mixed "quotes are working" hopefully\'' ],
			[ [ 'post', 'create', '--post_title=Escaped "double "quotes!' ], 'post create --post_title="Escaped \"double \"quotes!"' ],
			[ [ 'post', 'create', "--post_title=Escaped 'single 'quotes!" ], "post create --post_title='Escaped \'single \'quotes!'" ],
			[ [ 'search-replace', '//old-domain.com', '//new-domain.com', 'specifictable', '--all-tables' ], 'search-replace "//old-domain.com" "//new-domain.com" "specifictable" --all-tables' ],
			[ [ 'i18n', 'make-pot', '/home/wporgdev/co/wordpress/trunk', '/home/wporgdev/co/wp-pot/trunk/wordpress-continents-cities.pot', '--include=wp-admin/includes/continents-cities.php', '--package-name=WordPress', '--headers={"Report-Msgid-Bugs-To":"https://core.trac.wordpress.org/"}', "--file-comment=Copyright (C) 2019 by the contributors\nThis file is distributed under the same license as the WordPress package.", '--skip-js', '--skip-audit', '--ignore-domain' ], "i18n make-pot '/home/wporgdev/co/wordpress/trunk' '/home/wporgdev/co/wp-pot/trunk/wordpress-continents-cities.pot' --include=\"wp-admin/includes/continents-cities.php\" --package-name='WordPress' --headers='{\"Report-Msgid-Bugs-To\":\"https://core.trac.wordpress.org/\"}' --file-comment='Copyright (C) 2019 by the contributors\nThis file is distributed under the same license as the WordPress package.' --skip-js --skip-audit --ignore-domain" ],
		];
	}

	/**
	 * @dataProvider parseStrToArgvData
	 * @param array<int, string> $expected
	 * @param string $parseable_string
	 */
	#[DataProvider( 'parseStrToArgvData' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testParseStrToArgv( $expected, $parseable_string ): void {
		$this->assertEquals( $expected, Utils\parse_str_to_argv( $parseable_string ) );
	}

	/**
	 * Data provider for testParseStrToArgvStripsQuotesFromAssocValues.
	 *
	 * @return array
	 */
	public static function parseStrToArgvStripsQuotesFromAssocValuesData() {
		return [
			'double quotes with spaces'   => [ 'cli foo --bar="baz quax"', [ 'cli', 'foo', '--bar=baz quax' ] ],
			'single quotes with spaces'   => [ "cli foo --bar='baz quax'", [ 'cli', 'foo', '--bar=baz quax' ] ],
			'no quotes'                   => [ 'cli foo --bar=baz', [ 'cli', 'foo', '--bar=baz' ] ],
			'empty double quotes'         => [ 'cli foo --bar=""', [ 'cli', 'foo', '--bar=' ] ],
			'empty single quotes'         => [ "cli foo --bar=''", [ 'cli', 'foo', '--bar=' ] ],
			'escaped double quotes'       => [ 'cli foo --bar="baz \"quax\""', [ 'cli', 'foo', '--bar=baz "quax"' ] ],
			'escaped single quotes'       => [ "cli foo --bar='baz \\'quax\\''", [ 'cli', 'foo', "--bar=baz 'quax'" ] ],
			'single char double quotes'   => [ 'media import "/path/img.jpg" --post_id="1" --featured_image --porcelain', [ 'media', 'import', '/path/img.jpg', '--post_id=1', '--featured_image', '--porcelain' ] ],
			'single char single quotes'   => [ "media import '/path/img.jpg' --post_id='1' --featured_image --porcelain", [ 'media', 'import', '/path/img.jpg', '--post_id=1', '--featured_image', '--porcelain' ] ],
			'single digit double quotes'  => [ '--post_id="1"', [ '--post_id=1' ] ],
			'single letter double quotes' => [ '--key="a"', [ '--key=a' ] ],
		];
	}

	/**
	 * Test that associative arguments with quoted values are properly parsed
	 * when passed to WP_CLI::runcommand().
	 *
	 * @dataProvider parseStrToArgvStripsQuotesFromAssocValuesData
	 * @see https://github.com/wp-cli/wp-cli/issues/5541
	 * @param string $input
	 * @param array<int, string> $expected
	 */
	#[DataProvider( 'parseStrToArgvStripsQuotesFromAssocValuesData' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testParseStrToArgvStripsQuotesFromAssocValues( $input, $expected ): void {
		$result = Utils\parse_str_to_argv( $input );
		$this->assertEquals( $expected, $result );
	}

	public function testAssocArgsToString(): void {
		// Strip quotes for Windows compat.
		$strip_quotes = function ( $str ) {
			return str_replace( [ '"', "'" ], '', $str );
		};

		$expected = " --url='foo.dev' --porcelain --apple='banana'";
		$input    = [
			'url'       => 'foo.dev',
			'porcelain' => true,
			'apple'     => 'banana',
		];
		$actual   = Utils\assoc_args_to_str( $input );
		$this->assertSame( $strip_quotes( $expected ), $strip_quotes( $actual ) );

		$expected = " --url='foo.dev' --require='file-a.php' --require='file-b.php' --porcelain --apple='banana'";
		$input    = [
			'url'       => 'foo.dev',
			'require'   => [
				'file-a.php',
				'file-b.php',
			],
			'porcelain' => true,
			'apple'     => 'banana',
		];
		$actual   = Utils\assoc_args_to_str( $input );
		$this->assertSame( $strip_quotes( $expected ), $strip_quotes( $actual ) );
	}

	public function testAssocArgsToStringWithSensitiveArgs(): void {
		// Strip quotes for Windows compat.
		$strip_quotes = function ( $str ) {
			return str_replace( [ '"', "'" ], '', $str );
		};

		// Test with sensitive arguments masked
		$expected       = " --username='admin' --password='[REDACTED]' --api-key='[REDACTED]' --debug";
		$input          = [
			'username' => 'admin',
			'password' => 'secretpassword123',
			'api-key'  => 'myapikey456',
			'debug'    => true,
		];
		$sensitive_args = [ 'password', 'api-key' ];
		$actual         = Utils\assoc_args_to_str( $input, $sensitive_args );
		$this->assertSame( $strip_quotes( $expected ), $strip_quotes( $actual ) );

		// Verify sensitive values are not present in output
		$this->assertStringNotContainsString( 'secretpassword123', $actual );
		$this->assertStringNotContainsString( 'myapikey456', $actual );

		// Verify non-sensitive values are present
		$this->assertStringContainsString( 'admin', $actual );

		// Test with array values in sensitive arguments
		$expected       = " --username='admin' --token='[REDACTED]' --token='[REDACTED]'";
		$input          = [
			'username' => 'admin',
			'token'    => [
				'token1',
				'token2',
			],
		];
		$sensitive_args = [ 'token' ];
		$actual         = Utils\assoc_args_to_str( $input, $sensitive_args );
		$this->assertSame( $strip_quotes( $expected ), $strip_quotes( $actual ) );
		$this->assertStringNotContainsString( 'token1', $actual );
		$this->assertStringNotContainsString( 'token2', $actual );
	}

	public function testAssocArgsToStringWithInvalidKeys(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( "Invalid associative argument key '$(id -u)'." );

		Utils\assoc_args_to_str( [ '$(id -u)' => true ] );
	}

	public function testMysqlHostToCLIArgs(): void {
		// Test hostname only, with and without 'p:' modifier.
		$expected = [
			'host' => 'hostname',
		];
		$testcase = 'hostname';
		$this->assertEquals( $expected, Utils\mysql_host_to_cli_args( $testcase ) );

		$testcase = 'p:hostname';
		$this->assertEquals( $expected, Utils\mysql_host_to_cli_args( $testcase ) );

		// Test hostname with port number, with and without 'p:' modifier
		$expected = [
			'host'     => 'hostname',
			'port'     => 3306,
			'protocol' => 'tcp',
		];
		$testcase = 'hostname:3306';
		$this->assertEquals( $expected, Utils\mysql_host_to_cli_args( $testcase ) );

		$testcase = 'p:hostname:3306';
		$this->assertEquals( $expected, Utils\mysql_host_to_cli_args( $testcase ) );

		// Test hostname with socket path, with and without 'p:' modifier.
		$expected = [
			'host'   => 'hostname',
			'socket' => '/path/to/socket',
		];
		$testcase = 'hostname:/path/to/socket';
		$this->assertEquals( $expected, Utils\mysql_host_to_cli_args( $testcase ) );

		$testcase = 'p:hostname:/path/to/socket';
		$this->assertEquals( $expected, Utils\mysql_host_to_cli_args( $testcase ) );
	}

	public function testForceEnvOnNixSystems(): void {
		$env_is_windows = getenv( 'WP_CLI_TEST_IS_WINDOWS' );

		putenv( 'WP_CLI_TEST_IS_WINDOWS=0' );
		$this->assertSame( '/usr/bin/env cmd', Utils\force_env_on_nix_systems( 'cmd' ) );
		$this->assertSame( '/usr/bin/env cmd', Utils\force_env_on_nix_systems( '/usr/bin/env cmd' ) );

		putenv( 'WP_CLI_TEST_IS_WINDOWS=1' );
		$this->assertSame( 'cmd', Utils\force_env_on_nix_systems( 'cmd' ) );
		$this->assertSame( 'cmd', Utils\force_env_on_nix_systems( '/usr/bin/env cmd' ) );

		putenv( false === $env_is_windows ? 'WP_CLI_TEST_IS_WINDOWS' : "WP_CLI_TEST_IS_WINDOWS=$env_is_windows" );
	}

	public function testNormalizeEols(): void {
		$this->assertSame( "\na\ra\na\n", Utils\normalize_eols( "\r\na\ra\r\na\r\n" ) );
	}

	public function testGetTempDir(): void {
		$this->assertTrue( '/' === substr( Utils\get_temp_dir(), -1 ) );
	}

	public function testMakeTempFile(): void {
		$file = Utils\make_temp_file();
		$this->assertFileExists( $file );
		$this->assertFalse( is_link( $file ) );
		if ( ! Utils\is_windows() ) {
			$this->assertSame( '0600', substr( sprintf( '%o', (int) fileperms( $file ) ), -4 ) );
		}
		unlink( $file );

		$file_with_suffix = Utils\make_temp_file( 'wp-test-', '.phar' );
		$this->assertFileExists( $file_with_suffix );
		$this->assertStringEndsWith( '.phar', $file_with_suffix );
		unlink( $file_with_suffix );
	}

	public function testMakeTempFileInvalidPrefixOrSuffix(): void {
		$class_wp_cli_capture_exit = new \ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$class_wp_cli_capture_exit->setAccessible( true );
		}
		$prev_capture_exit = $class_wp_cli_capture_exit->getValue();
		$prev_logger       = WP_CLI::get_logger();

		$class_wp_cli_capture_exit->setValue( null, true );
		WP_CLI::set_logger( new Loggers\Execution() );

		$invalid_inputs = [
			[ '../prefix', '' ],
			[ 'prefix/', '' ],
			[ 'prefix\\', '' ],
			[ "prefix\0", '' ],
			[ 'prefix', '../suffix' ],
			[ 'prefix', '/suffix' ],
			[ 'prefix', '\\suffix' ],
			[ 'prefix', "suffix\0" ],
		];

		try {
			foreach ( $invalid_inputs as [ $prefix, $suffix ] ) {
				try {
					Utils\make_temp_file( $prefix, $suffix );
					$this->fail( 'Expected ExitException for invalid prefix/suffix.' );
				} catch ( ExitException $ex ) {
					$this->assertSame( 1, $ex->getCode() );
				}
			}
		} finally {
			$class_wp_cli_capture_exit->setValue( null, $prev_capture_exit );
			WP_CLI::set_logger( $prev_logger );
		}
	}

	public function testMakeTempDir(): void {
		$dir = Utils\make_temp_dir();
		$this->assertDirectoryExists( $dir );
		$this->assertFalse( is_link( rtrim( $dir, '/\\' ) ) );
		$this->assertTrue( '/' === substr( $dir, -1 ) );
		if ( ! Utils\is_windows() ) {
			$this->assertSame( '0700', substr( sprintf( '%o', (int) fileperms( $dir ) ), -4 ) );
		}
		rmdir( $dir );
	}

	public function testMakeTempDirInvalidPrefix(): void {
		$class_wp_cli_capture_exit = new \ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$class_wp_cli_capture_exit->setAccessible( true );
		}
		$prev_capture_exit = $class_wp_cli_capture_exit->getValue();
		$prev_logger       = WP_CLI::get_logger();

		$class_wp_cli_capture_exit->setValue( null, true );
		WP_CLI::set_logger( new Loggers\Execution() );

		$invalid_prefixes = [
			'../prefix',
			'prefix/',
			'prefix\\',
			"prefix\0",
		];

		try {
			foreach ( $invalid_prefixes as $prefix ) {
				try {
					Utils\make_temp_dir( $prefix );
					$this->fail( 'Expected ExitException for invalid prefix.' );
				} catch ( ExitException $ex ) {
					$this->assertSame( 1, $ex->getCode() );
				}
			}
		} finally {
			$class_wp_cli_capture_exit->setValue( null, $prev_capture_exit );
			WP_CLI::set_logger( $prev_logger );
		}
	}

	public function testHttpRequestBadAddress(): void {
		// Save WP_CLI state.
		$class_wp_cli_capture_exit = new \ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$class_wp_cli_capture_exit->setAccessible( true );
		}
		$prev_capture_exit = $class_wp_cli_capture_exit->getValue();

		$prev_logger = WP_CLI::get_logger();

		// Enable exit exception.
		$class_wp_cli_capture_exit->setValue( null, true );

		$logger = new Loggers\Execution();
		WP_CLI::set_logger( $logger );

		$exception = null;
		try {
			Utils\http_request( 'GET', 'https://nosuchhost_asdf_asdf_asdf.com', null /*data*/, [] /*headers*/, [ 'timeout' => 0.01 ] );
		} catch ( ExitException $ex ) {
			$exception = $ex;
		}
		$this->assertTrue( null !== $exception );
		$this->assertTrue( 1 === $exception->getCode() );
		$this->assertTrue( empty( $logger->stdout ) );
		$this->assertTrue( false === strpos( $logger->stderr, 'Warning' ) );
		$this->assertTrue( 0 === strpos( $logger->stderr, 'Error: Failed to get url' ) );

		// Restore.
		$class_wp_cli_capture_exit->setValue( null, $prev_capture_exit );
		WP_CLI::set_logger( $prev_logger );
	}

	public static function dataHttpRequestBadCAcert(): array {
		return [
			'default request'  => [
				[],
				RuntimeException::class,
				'cURL error 77:',
			],
			'secure request'   => [
				[ 'insecure' => false ],
				RuntimeException::class,
				'cURL error 77:',
			],
			'insecure request' => [
				[ 'insecure' => true ],
				false,
				'Warning: Re-trying without verify after failing to get verified url',
			],
		];
	}

	/**
	 * @dataProvider dataHttpRequestBadCAcert
	 *
	 * @param array<string, mixed>           $additional_options Associative array of additional options to pass to http_request().
	 * @param class-string<\Throwable>|false $exception          Class of the exception to expect, or false if no exception expected.
	 * @param string                         $exception_message  Message of the exception to expect.
	 */
	#[DataProvider( 'dataHttpRequestBadCAcert' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testHttpRequestBadCAcert( $additional_options, $exception, $exception_message ): void {
		if ( ! extension_loaded( 'curl' ) ) {
			$this->markTestSkipped( 'curl not available' );
		}

		// Save WP_CLI state.
		$prev_logger = WP_CLI::get_logger();

		// Create temporary file to use as a bad certificate file.
		$bad_cacert_path = tempnam( sys_get_temp_dir(), 'wp-cli-badcacert-pem-' );
		file_put_contents( $bad_cacert_path, "-----BEGIN CERTIFICATE-----\nasdfasdf\n-----END CERTIFICATE-----\n" );

		$options = array_merge(
			[
				'halt_on_error' => false,
				'verify'        => $bad_cacert_path,
			],
			$additional_options
		);

		if ( false !== $exception ) {
			$this->expectException( $exception );
			$this->expectExceptionMessage( $exception_message );
		}

		$logger = new Loggers\Execution();
		WP_CLI::set_logger( $logger );

		Utils\http_request( 'GET', 'https://example.com', null, [], $options );

		// Restore.
		WP_CLI::set_logger( $prev_logger );

		$this->assertTrue( empty( $logger->stdout ) );
		$this->assertNotFalse( strpos( $logger->stderr, $exception_message ) );
	}

	public function testHttpRequestInsecureSelfSignedCert(): void {
		if ( ! extension_loaded( 'curl' ) || ! extension_loaded( 'openssl' ) ) {
			$this->markTestSkipped( 'curl and openssl extensions are required.' );
		}

		$privkey = openssl_pkey_new(
			[
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			]
		);
		if ( false === $privkey ) {
			$this->markTestSkipped( 'Could not generate OpenSSL private key.' );
		}

		$csr = openssl_csr_new( [ 'commonName' => '127.0.0.1' ], $privkey );
		if ( is_bool( $csr ) ) {
			$this->markTestSkipped( 'Could not generate OpenSSL CSR.' );
		}

		$x509 = openssl_csr_sign( $csr, null, $privkey, 1 );
		if ( false === $x509 ) {
			$this->markTestSkipped( 'Could not sign self-signed certificate.' );
		}

		openssl_x509_export( $x509, $certout );
		openssl_pkey_export( $privkey, $pkeyout );

		$pem_file = tempnam( sys_get_temp_dir(), 'wp-cli-self-signed-' );
		if ( false === $pem_file ) {
			$this->fail( 'Could not create temporary PEM file.' );
		}
		file_put_contents( $pem_file, $certout . $pkeyout );

		$server_script = tempnam( sys_get_temp_dir(), 'wp-cli-tls-server-' );
		if ( false === $server_script ) {
			unlink( $pem_file );
			$this->fail( 'Could not create temporary server script.' );
		}

		$server_code = sprintf(
			'<?php
$ctx = stream_context_create( [ "ssl" => [ "local_cert" => %s, "verify_peer" => false ] ] );
$server = stream_socket_server( "tls://127.0.0.1:0", $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx );
if ( ! $server ) {
	exit( 1 );
}
echo stream_socket_get_name( $server, false ) . "\n";
flush();
for ( $i = 0; $i < 6; $i++ ) {
	$client = @stream_socket_accept( $server, 5 );
	if ( ! $client ) {
		continue;
	}
	@fread( $client, 1024 );
	@fwrite( $client, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nOK" );
	fclose( $client );
}
',
			var_export( $pem_file, true )
		);
		file_put_contents( $server_script, $server_code );

		$cmd   = escapeshellarg( Utils\get_php_binary() ) . ' ' . escapeshellarg( $server_script );
		$pipes = [];
		$proc  = Utils\proc_open_compat(
			$cmd,
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes
		);

		$prev_logger = WP_CLI::get_logger();
		$logger      = new Loggers\Execution();
		WP_CLI::set_logger( $logger );

		try {
			if ( ! $proc ) {
				$this->fail( 'Could not launch temporary TLS server.' );
			}

			$address = trim( (string) fgets( $pipes[1] ) );
			$this->assertNotSame( '', $address );

			$url = "https://{$address}/";

			// Without insecure => true, a self-signed cert fails with cURL error 60.
			try {
				Utils\http_request( 'GET', $url, null, [], [ 'halt_on_error' => false ] );
				$this->fail( 'Expected RuntimeException for self-signed certificate without insecure option.' );
			} catch ( RuntimeException $e ) {
				$this->assertStringContainsString( 'cURL error 60:', $e->getMessage() );
			}

			// With insecure => true, cURL error 60 retries with verify => false and succeeds.
			$response = Utils\http_request(
				'GET',
				$url,
				null,
				[],
				[
					'insecure'      => true,
					'halt_on_error' => false,
				]
			);

			$this->assertSame( 200, $response->status_code );
			$this->assertSame( 'OK', $response->body );
			$this->assertStringContainsString( 'Warning: Re-trying without verify after failing to get verified url', $logger->stderr );
		} finally {
			WP_CLI::set_logger( $prev_logger );
			foreach ( $pipes as $pipe ) {
				if ( is_resource( $pipe ) ) {
					fclose( $pipe );
				}
			}
			if ( is_resource( $proc ) ) {
				proc_terminate( $proc );
				proc_close( $proc );
			}
			unlink( $pem_file );
			unlink( $server_script );
		}
	}

	public function testHttpRequestOptionsHookAppliesControlOptions(): void {
		$hooks_prop = new ReflectionProperty( 'WP_CLI', 'hooks' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$hooks_prop->setAccessible( true );
		}
		$prev_hooks = $hooks_prop->getValue();

		$hooks_passed_prop = new ReflectionProperty( 'WP_CLI', 'hooks_passed' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$hooks_passed_prop->setAccessible( true );
		}
		$prev_hooks_passed = $hooks_passed_prop->getValue();

		$prev_logger = WP_CLI::get_logger();
		$logger      = new Loggers\Execution();
		WP_CLI::set_logger( $logger );

		try {
			WP_CLI::add_hook(
				'http_request_options',
				static function ( $options ) {
					$options['halt_on_error'] = false;
					return $options;
				}
			);

			$transport = new class() implements \WpOrg\Requests\Transport {
				/** @var int */
				public $calls = 0;

				/**
				 * @param string              $url
				 * @param array<mixed>        $headers
				 * @param array<mixed>|string $data
				 * @param array<mixed>        $options
				 * @return string
				 */
				public function request( $url, $headers = [], $data = [], $options = [] ) {
					++$this->calls;
					throw new \WpOrg\Requests\Exception( 'Simulated failure', 'mockerror' );
				}

				/**
				 * @param array<mixed> $requests
				 * @param array<mixed> $options
				 * @return array<mixed>
				 */
				public function request_multiple( $requests, $options ) {
					return [];
				}

				/**
				 * @param array<string, bool> $capabilities
				 * @return bool
				 */
				public static function test( $capabilities = [] ) {
					return true;
				}
			};

			try {
				// Without the hook setting halt_on_error => false, this would call WP_CLI::error().
				Utils\http_request( 'GET', 'https://example.com', null, [], [ 'transport' => $transport ] );
				$this->fail( 'Expected RuntimeException when hook sets halt_on_error => false.' );
			} catch ( RuntimeException $e ) {
				$this->assertStringContainsString( 'Simulated failure', $e->getMessage() );
			}

			$this->assertSame( 1, $transport->calls );
		} finally {
			$hooks_prop->setValue( null, $prev_hooks );
			$hooks_passed_prop->setValue( null, $prev_hooks_passed );
			WP_CLI::set_logger( $prev_logger );
		}
	}

	public function testHttpRequestOptionsHookHonorsMaxRetries(): void {
		$hooks_prop = new ReflectionProperty( 'WP_CLI', 'hooks' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$hooks_prop->setAccessible( true );
		}
		$prev_hooks = $hooks_prop->getValue();

		$hooks_passed_prop = new ReflectionProperty( 'WP_CLI', 'hooks_passed' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$hooks_passed_prop->setAccessible( true );
		}
		$prev_hooks_passed = $hooks_passed_prop->getValue();

		try {
			WP_CLI::add_hook(
				'http_request_options',
				static function ( $options ) {
					$options['max_retries'] = 0;
					return $options;
				}
			);

			$transport_spy = new Mock_Requests_Transport();

			try {
				Utils\http_request(
					'GET',
					'https://example.com',
					null,
					[],
					[
						'halt_on_error' => false,
						'transport'     => $transport_spy,
					]
				);
				$this->fail( 'Expected RuntimeException when hook sets max_retries => 0.' );
			} catch ( RuntimeException $e ) {
				$this->assertStringContainsString( 'after 0 attempts', $e->getMessage() );
			}

			$this->assertCount( 0, $transport_spy->requests );
		} finally {
			$hooks_prop->setValue( null, $prev_hooks );
			$hooks_passed_prop->setValue( null, $prev_hooks_passed );
		}
	}

	/**
	 * @dataProvider dataHttpRequestVerify
	 * @param bool|string $expected
	 * @param array<string, mixed> $options
	 */
	#[DataProvider( 'dataHttpRequestVerify' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testHttpRequestVerify( $expected, $options ): void {
		$transport_spy        = new Mock_Requests_Transport();
		$options['transport'] = $transport_spy;

		Utils\http_request( 'GET', 'https://wordpress.org', null /*data*/, [] /*headers*/, $options );

		$this->assertCount( 1, $transport_spy->requests );
		$this->assertEquals( $expected, $transport_spy->requests[0]['options']['verify'] );
	}

	public static function dataHttpRequestVerify(): array {
		return [
			'not passed'    => [
				true,
				[],
			],
			'true'          => [
				true,
				[ 'verify' => true ],
			],
			'false'         => [
				false,
				[ 'verify' => false ],
			],
			'custom cacert' => [
				__FILE__,
				[ 'verify' => __FILE__ ],
			],
		];
	}

	public function testGetDefaultCaCert(): void {
		$default_cert = Utils\get_default_cacert();
		$this->assertStringEndsWith(
			'/rmccue/requests/certificates/cacert.pem',
			$default_cert
		);
		$this->assertFileExists( $default_cert );
	}

	/**
	 * @dataProvider dataPastTenseVerb
	 */
	#[DataProvider( 'dataPastTenseVerb' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testPastTenseVerb( string $verb, string $expected ): void {
		$this->assertSame( $expected, Utils\past_tense_verb( $verb ) );
	}

	public static function dataPastTenseVerb(): array {
		return [
			// Known to be used by commands.
			[ 'activate', 'activated' ],
			[ 'deactivate', 'deactivated' ],
			[ 'delete', 'deleted' ],
			[ 'import', 'imported' ],
			[ 'install', 'installed' ],
			[ 'network activate', 'network activated' ],
			[ 'network deactivate', 'network deactivated' ],
			[ 'regenerate', 'regenerated' ],
			[ 'reset', 'reset' ],
			[ 'spam', 'spammed' ],
			[ 'toggle', 'toggled' ],
			[ 'uninstall', 'uninstalled' ],
			[ 'unspam', 'unspammed' ],
			[ 'update', 'updated' ],
			// Some others.
			[ 'call', 'called' ],
			[ 'check', 'checked' ],
			[ 'crop', 'cropped' ],
			[ 'fix', 'fixed' ], // One vowel + final "x" excluded.
			[ 'ah', 'ahed' ], // One vowel + final "h" excluded.
			[ 'show', 'showed' ], // One vowel + final "w" excluded.
			[ 'ski', 'skied' ],
			[ 'slay', 'slayed' ], // One vowel + final "y" excluded (nearly all irregular anyway).
			[ 'submit', 'submited' ], // BUG: multi-voweled verbs that double not catered for - should be "submitted".
			[ 'try', 'tried' ],
			[ 'unpin', 'unpinned' ], // "un" prefix + one vowel + final consonant.
			[ 'unlock', 'unlocked' ],
			[ 'untrash', 'untrashed' ],
		];
	}

	/**
	 * @dataProvider dataExpandGlobs
	 * @param string $path
	 * @param array<int, string> $expected
	 */
	#[DataProvider( 'dataExpandGlobs' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testExpandGlobs( $path, $expected ): void {
		$expand_globs_no_glob_brace = getenv( 'WP_CLI_TEST_EXPAND_GLOBS_NO_GLOB_BRACE' );

		$dir      = __DIR__ . '/data/expand_globs/';
		$concat   = function ( $v ) use ( $dir ) {
			return $dir . $v;
		};
		$expected = array_map( $concat, $expected );
		sort( $expected );

		putenv( 'WP_CLI_TEST_EXPAND_GLOBS_NO_GLOB_BRACE=0' );
		$out = Utils\expand_globs( $dir . $path );
		sort( $out );
		$this->assertSame( $expected, $out );

		putenv( 'WP_CLI_TEST_EXPAND_GLOBS_NO_GLOB_BRACE=1' );
		$out = Utils\expand_globs( $dir . $path );
		sort( $out );
		$this->assertSame( $expected, $out );

		putenv( false === $expand_globs_no_glob_brace ? 'WP_CLI_TEST_EXPAND_GLOBS_NO_GLOB_BRACE' : "WP_CLI_TEST_EXPAND_GLOBS_NO_GLOB_BRACE=$expand_globs_no_glob_brace" );
	}

	public static function dataExpandGlobs(): array {
		// Files in "data/expand_globs": foo.ab1, foo.ab2, foo.efg1, foo.efg2, bar.ab1, bar.ab2, baz.ab1, baz.ac1, baz.efg2.
		return [
			[ 'foo.ab1', [ 'foo.ab1' ] ],
			[ '{foo,bar}.ab1', [ 'foo.ab1', 'bar.ab1' ] ],
			[ '{foo,baz}.a{b,c}1', [ 'foo.ab1', 'baz.ab1', 'baz.ac1' ] ],
			[ '{foo,baz}.{ab,ac}1', [ 'foo.ab1', 'baz.ab1', 'baz.ac1' ] ],
			[ '{foo,bar}.{ab1,efg1}', [ 'foo.ab1', 'foo.efg1', 'bar.ab1' ] ],
			[ '{foo,bar,baz}.{ab,ac,efg}1', [ 'foo.ab1', 'foo.efg1', 'bar.ab1', 'baz.ab1', 'baz.ac1' ] ],
			[ '{foo,ba{r,z}}.ab1', [ 'foo.ab1', 'bar.ab1', 'baz.ab1' ] ],
			[ '{foo,ba{r,z}}.{ab1,efg1}', [ 'foo.ab1', 'foo.efg1', 'bar.ab1', 'baz.ab1' ] ],
			[ '{foo,bar}.{ab{1,2},efg1}', [ 'foo.ab1', 'foo.ab2', 'foo.efg1', 'bar.ab1', 'bar.ab2' ] ],
			[ '{foo,ba{r,z}}.{a{b,c}{1,2},efg{1,2}}', [ 'foo.ab1', 'foo.ab2', 'foo.efg1', 'foo.efg2', 'bar.ab1', 'bar.ab2', 'baz.ab1', 'baz.ac1', 'baz.efg2' ] ],

			[ 'no_such_file', [ 'no_such_file' ] ], // Documenting this behaviour here, which is odd (though advertized) - more natural to return an empty array.
		];
	}

	/**
	 * @dataProvider dataReportBatchOperationResults
	 * @param string $stdout
	 * @param string $stderr
	 * @param string $noun
	 * @param string $verb
	 * @param int $total
	 * @param int $successes
	 * @param int $failures
	 * @param int|null $skips
	 */
	#[DataProvider( 'dataReportBatchOperationResults' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testReportBatchOperationResults( $stdout, $stderr, $noun, $verb, $total, $successes, $failures, $skips ): void {
		// Save WP_CLI state.
		$class_wp_cli_capture_exit = new \ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$class_wp_cli_capture_exit->setAccessible( true );
		}
		$prev_capture_exit = $class_wp_cli_capture_exit->getValue();

		$prev_logger = WP_CLI::get_logger();

		// Enable exit exception.
		$class_wp_cli_capture_exit->setValue( null, true );

		$logger = new Loggers\Execution();
		WP_CLI::set_logger( $logger );

		try {
			Utils\report_batch_operation_results( $noun, $verb, $total, $successes, $failures, $skips );
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		} catch ( ExitException $ex ) {
			// Expected when the batch operation reports an error.
		}
		$this->assertSame( $stdout, $logger->stdout );
		$this->assertSame( $stderr, $logger->stderr );

		// Restore.
		$class_wp_cli_capture_exit->setValue( null, $prev_capture_exit );
		WP_CLI::set_logger( $prev_logger );
	}

	public static function dataReportBatchOperationResults(): array {
		return [
			[ "Success: Noun already verbed.\n", '', 'noun', 'verb', 1, 0, 0, null ],
			[ "Success: Verbed 1 of 1 nouns.\n", '', 'noun', 'verb', 1, 1, 0, null ],
			[ "Success: Verbed 1 of 2 nouns.\n", '', 'noun', 'verb', 2, 1, 0, null ],
			[ "Success: Verbed 2 of 2 nouns.\n", '', 'noun', 'verb', 2, 2, 0, 0 ],
			[ "Success: Verbed 1 of 2 nouns (1 skipped).\n", '', 'noun', 'verb', 2, 1, 0, 1 ],
			[ "Success: Verbed 2 of 4 nouns (2 skipped).\n", '', 'noun', 'verb', 4, 2, 0, 2 ],
			[ '', "Error: No nouns verbed.\n", 'noun', 'verb', 1, 0, 1, null ],
			[ '', "Error: No nouns verbed.\n", 'noun', 'verb', 2, 0, 1, null ],
			[ '', "Error: No nouns verbed (2 failed).\n", 'noun', 'verb', 3, 0, 2, 0 ],
			[ '', "Error: No nouns verbed (2 failed, 1 skipped).\n", 'noun', 'verb', 3, 0, 2, 1 ],
			[ '', "Error: Only verbed 1 of 2 nouns.\n", 'noun', 'verb', 2, 1, 1, null ],
			[ '', "Error: Only verbed 1 of 3 nouns (2 failed).\n", 'noun', 'verb', 3, 1, 2, 0 ],
			[ '', "Error: Only verbed 1 of 6 nouns (3 failed, 2 skipped).\n", 'noun', 'verb', 6, 1, 3, 2 ],
		];
	}

	public function testGetPHPBinary(): void {
		$env_php_used = getenv( 'WP_CLI_PHP_USED' );
		$env_php      = getenv( 'WP_CLI_PHP' );

		putenv( 'WP_CLI_PHP_USED' );
		putenv( 'WP_CLI_PHP' );
		$get_php_binary = Utils\get_php_binary();
		$this->assertTrue( is_executable( $get_php_binary ) );

		putenv( 'WP_CLI_PHP_USED=/my-php-5.3' );
		putenv( 'WP_CLI_PHP' );
		$get_php_binary = Utils\get_php_binary();
		$this->assertSame( $get_php_binary, '/my-php-5.3' );

		putenv( 'WP_CLI_PHP=/my-php-7.3' );
		$get_php_binary = Utils\get_php_binary();
		$this->assertSame( $get_php_binary, '/my-php-5.3' ); // WP_CLI_PHP_USED wins.

		putenv( 'WP_CLI_PHP_USED' );
		$get_php_binary = Utils\get_php_binary();
		$this->assertSame( $get_php_binary, '/my-php-7.3' );

		putenv( false === $env_php_used ? 'WP_CLI_PHP_USED' : "WP_CLI_PHP_USED=$env_php_used" );
		putenv( false === $env_php ? 'WP_CLI_PHP' : "WP_CLI_PHP=$env_php" );
	}

	/**
	 * @dataProvider dataProcOpenCompatWinEnv
	 * @param string $cmd
	 * @param array<string, string> $env
	 * @param string $expected_cmd
	 * @param array<string, string> $expected_env
	 */
	#[DataProvider( 'dataProcOpenCompatWinEnv' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testProcOpenCompatWinEnv( $cmd, $env, $expected_cmd, $expected_env ): void {
		$env_is_windows = getenv( 'WP_CLI_TEST_IS_WINDOWS' );

		putenv( 'WP_CLI_TEST_IS_WINDOWS=1' );

		$cmd = Utils\_proc_open_compat_win_env( $cmd, $env );
		$this->assertSame( $expected_cmd, $cmd );
		$this->assertSame( $expected_env, $env );

		putenv( false === $env_is_windows ? 'WP_CLI_TEST_IS_WINDOWS' : "WP_CLI_TEST_IS_WINDOWS=$env_is_windows" );
	}

	public function testProcOpenCompatStartsInCurrentDirectory(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Uses the pwd command.' );
		}

		$original_dir = getcwd();
		$temp_dir     = realpath( sys_get_temp_dir() );
		$this->assertIsString( $original_dir );
		$this->assertIsString( $temp_dir );

		chdir( $temp_dir );
		$pipes = [];
		$proc  = Utils\proc_open_compat( 'pwd -P', [ 1 => [ 'pipe', 'w' ] ], $pipes );
		chdir( $original_dir );

		$this->assertIsResource( $proc );
		$output = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		proc_close( $proc );

		$this->assertIsString( $output );
		$this->assertSame( $temp_dir, trim( $output ) );
	}

	public static function dataProcOpenCompatWinEnv(): array {
		return [
			[ 'echo', [], 'echo', [] ],
			[ 'ENV=blah echo', [], 'echo', [ 'ENV' => 'blah' ] ],
			[ 'ENV="blah blah" echo', [], 'echo', [ 'ENV' => 'blah blah' ] ],
			[ 'ENV_1="blah1 blah1" ENV_2="blah2" ENV_3=blah3 echo', [], 'echo', [ 'ENV_1' => 'blah1 blah1', 'ENV_2' => 'blah2', 'ENV_3' => 'blah3' ] ],
			[ 'ENV= echo', [], 'echo', [ 'ENV' => '' ] ],
			[ 'ENV=0 echo', [], 'echo', [ 'ENV' => '0' ] ],

			// With `$env` set.
			[ 'echo', [ 'ENV' => 'in' ], 'echo', [ 'ENV' => 'in' ] ],
			[ 'ENV=blah echo', [ 'ENV_1' => 'in1', 'ENV_2' => 'in2' ], 'echo', [ 'ENV_1' => 'in1', 'ENV_2' => 'in2', 'ENV' => 'blah' ] ],
			[ 'ENV="blah blah" echo', [ 'ENV' => 'in' ], 'echo', [ 'ENV' => 'blah blah' ] ],

			// Special cases.
			[ '1=1 echo', [], '1=1 echo', [] ], // Must begin with alphabetic or underscore.
			[ '_eNv=1 echo', [], 'echo', [ '_eNv' => '1' ] ], // Mixed-case and beginning with underscore allowed.
			[ 'ENV=\'blah blah\' echo', [], 'echo', [ 'ENV' => 'blah blah' ] ],
			[ 'ENV=\'\' echo', [], 'echo', [ 'ENV' => '' ] ],
			[ 'ENV="" echo', [], 'echo', [ 'ENV' => '' ] ],
			[ 'ENV=\'{"@foo":{"path":"foo"}}\' wp @foo', [], 'wp @foo', [ 'ENV' => '{"@foo":{"path":"foo"}}' ] ],
			[ 'ENV="\'foo\'" echo', [], 'echo', [ 'ENV' => '\'foo\'' ] ],
			[ 'ENV=\'unclosed echo', [], 'echo', [ 'ENV' => '\'unclosed' ] ],
			[ 'ENV="unclosed echo', [], 'echo', [ 'ENV' => '"unclosed' ] ],
			[ 'ENV=\'it\'\\\'\'s\' echo', [], 'echo', [ 'ENV' => '\'it\'\\\'\'s\'' ] ], // Embedded POSIX single-quote escaping is left literal.
		];
	}

	public static function dataEscLike(): array {
		return [
			[ 'howdy%', 'howdy\\%' ],
			[ 'howdy_', 'howdy\\_' ],
			[ 'howdy\\', 'howdy\\\\' ],
			[ 'howdy\\howdy%howdy_', 'howdy\\\\howdy\\%howdy\\_' ],
			[ 'howdy\'"[[]*#[^howdy]!+)(*&$#@!~|}{=--`/.,<>?', 'howdy\'"[[]*#[^howdy]!+)(*&$#@!~|}{=--`/.,<>?' ],
		];
	}

	/**
	 * @dataProvider dataEscLike
	 */
	#[DataProvider( 'dataEscLike' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_esc_like( string $input, string $expected ): void {
		$this->assertSame( $expected, Utils\esc_like( $input ) );
	}

	/**
	 * @dataProvider dataEscLike
	 */
	#[DataProvider( 'dataEscLike' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_esc_like_with_wpdb( string $input, string $expected ): void {
		global $wpdb;

		$wpdb = $this->createStub( WP_CLI_Mock_WPDB::class );
		$wpdb->method( 'esc_like' )
			->willReturn( addcslashes( $input, '_%\\' ) );

		$this->assertSame( $expected, Utils\esc_like( $input ) );
		$this->assertSame( $expected, Utils\esc_like( $input ) );
	}

	/**
	 * @dataProvider dataEscLike
	 */
	#[DataProvider( 'dataEscLike' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_esc_like_with_wpdb_being_null( string $input, string $expected ): void {
		global $wpdb;
		$wpdb = null;
		$this->assertSame( $expected, Utils\esc_like( $input ) );
	}

	/**
	 * @dataProvider dataIsJson
	 * @param string $argument
	 * @param bool $ignore_scalars
	 * @param bool $expected
	 */
	#[DataProvider( 'dataIsJson' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testIsJson( $argument, $ignore_scalars, $expected ): void {
		$this->assertSame( $expected, Utils\is_json( $argument, $ignore_scalars ) );
	}

	public static function dataIsJson(): array {
		return [
			[ '42', true, false ],
			[ '42', false, true ],
			[ '"test"', true, false ],
			[ '"test"', false, true ],
			[ '{"key1":"value1","key2":"value2"}', true, true ],
			[ '{"key1":"value1","key2":"value2"}', false, true ],
			[ '["value1","value2"]', true, true ],
			[ '["value1","value2"]', false, true ],
			[ '0', true, false ],
			[ '0', false, true ],
			[ '', true, false ],
			[ '', false, false ],
		];
	}

	/**
	 * @dataProvider dataParseShellArray
	 * @param array<string, mixed> $assoc_args
	 * @param array<int, string> $array_arguments
	 * @param array<string, mixed> $expected
	 */
	#[DataProvider( 'dataParseShellArray' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testParseShellArray( $assoc_args, $array_arguments, $expected ): void {
		$this->assertEquals( $expected, Utils\parse_shell_arrays( $assoc_args, $array_arguments ) );
	}

	public static function dataParseShellArray(): array {
		return [
			[ [ 'alpha' => '{"key":"value"}' ], [], [ 'alpha' => '{"key":"value"}' ] ],
			[ [ 'alpha' => '{"key":"value"}' ], [ 'alpha' ], [ 'alpha' => [ 'key' => 'value' ] ] ],
			[ [ 'alpha' => '{"key":"value"}' ], [ 'beta' ], [ 'alpha' => '{"key":"value"}' ] ],
			// Values are not necessarily strings, and anything is_json() rejects is left alone.
			[ [ 'alpha' => true ], [ 'alpha' ], [ 'alpha' => true ] ],
			[ [ 'alpha' => [ 'key' => 'value' ] ], [ 'alpha' ], [ 'alpha' => [ 'key' => 'value' ] ] ],
			[ [ 'alpha' => 'not json' ], [ 'alpha' ], [ 'alpha' => 'not json' ] ],
			[
				[
					'alpha' => '{"key":"value"}',
					'beta'  => true,
				],
				[ 'alpha', 'beta' ],
				[
					'alpha' => [ 'key' => 'value' ],
					'beta'  => true,
				],
			],
		];
	}

	/**
	 * @dataProvider dataPluralize
	 * @param string $singular
	 * @param int|null $count
	 * @param string $expected
	 */
	#[DataProvider( 'dataPluralize' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testPluralize( $singular, $count, $expected ): void {
		$this->assertSame( $expected, Utils\pluralize( $singular, $count ) );
	}

	public static function dataPluralize(): array {
		return [
			[ 'string', 1, 'string' ],
			[ 'string', 2, 'strings' ],
			[ 'string', null, 'strings' ],
		];
	}

	/**
	 * @dataProvider dataPickFields
	 * @param array<string|int, mixed>|object $data
	 * @param array<int, string|int> $fields
	 * @param array<string|int, mixed> $expected
	 */
	#[DataProvider( 'dataPickFields' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testPickFields( $data, $fields, $expected ): void {
		$this->assertEquals( $expected, Utils\pick_fields( $data, $fields ) );
	}

	public static function dataPickFields(): array {
		return [
			[ [ 'keyA' => 'valA', 'keyB' => 'valB', 'keyC' => 'valC' ], [ 'keyB' ], [ 'keyB' => 'valB' ] ],
			[ [ '1' => 'valA', '2' => 'valB', '3' => 'valC' ], [ '2' ], [ '2' => 'valB' ] ],
			[ [ 1 => 'valA', 2 => 'valB', 3 => 'valC' ], [ 2 ], [ 2 => 'valB' ] ],
			[ (object) [ 'keyA' => 'valA', 'keyB' => 'valB', 'keyC' => 'valC' ], [ 'keyB' ], [ 'keyB' => 'valB' ] ],
			[ [], [ 'keyB' ], [ 'keyB' => null ] ],
			[ [ 'keyA' => 'valA', 'keyB' => 'valB', 'keyC' => 'valC' ], [ 'keyD' ], [ 'keyD' => null ] ],
			[ [ 'keyA' => 'valA', 'keyB' => 'valB', 'keyC' => 'valC' ], [ 'keyA', 'keyB', 'keyC', 'keyD' ], [ 'keyA' => 'valA', 'keyB' => 'valB', 'keyC' => 'valC', 'keyD' => null ] ],
		];
	}

	/**
	 * @dataProvider dataParseUrl
	 * @param string $url
	 * @param int<-1, 7> $component
	 * @param bool $auto_add_scheme
	 * @param array<string, mixed>|string|false $expected
	 */
	#[DataProvider( 'dataParseUrl' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testParseUrl( $url, $component, $auto_add_scheme, $expected ): void {
		$this->assertEquals( $expected, Utils\parse_url( $url, $component, $auto_add_scheme ) );
	}

	public static function dataParseUrl(): array {
		return [
			[ 'http://user:pass@example.com:9090/path?arg=value#anchor', -1, true, [ 'scheme' => 'http', 'host' => 'example.com', 'port' => 9090, 'user' => 'user', 'pass' => 'pass', 'path' => '/path', 'query' => 'arg=value', 'fragment' => 'anchor' ] ],
			[ 'example.com:9090/path?arg=value#anchor', -1, true, [ 'scheme' => 'http', 'host' => 'example.com', 'port' => 9090, 'path' => '/path', 'query' => 'arg=value', 'fragment' => 'anchor' ] ],
			[ 'example.com:9090/path?arg=value#anchor', -1, false, [ 'host' => 'example.com', 'port' => 9090, 'path' => '/path', 'query' => 'arg=value', 'fragment' => 'anchor' ] ],
			[ 'https://example.com', PHP_URL_HOST, true, 'example.com' ],
		];
	}

	/**
	 * @dataProvider dataEscapeCsvValue
	 */
	#[DataProvider( 'dataEscapeCsvValue' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testEscapeCsvValue( string $input, string $expected ): void {
		$this->assertSame( $expected, Utils\escape_csv_value( $input ) );
	}

	public static function dataEscapeCsvValue(): array {
		return [
			// Values starting with special characters that should be escaped.
			[ '=formula', "'=formula" ],
			[ '+positive', "'+positive" ],
			[ '-negative', "'-negative" ],
			[ '@mention', "'@mention" ],
			[ "\tindented", "'\tindented" ],
			[ "\rcarriage", "'\rcarriage" ],

			// Values that should not be escaped.
			[ 'normal text', 'normal text' ],
			[ 'text with = in middle', 'text with = in middle' ],
			[ '123', '123' ],
			[ '', '' ],
			[ ' leading space', ' leading space' ],
			[ 'trailing space ', 'trailing space ' ],
			[ '=x==y=', "'=x==y=" ], // Only escapes when the first character is special
		];
	}

	public function testWriteCsv(): void {
		// Create a temporary file
		$temp_file = tmpfile();

		// Test data with various cases that need escaping
		$headers = [ 'name', 'formula', 'quoted', 'comma', 'backslash' ];
		$rows    = [
			[
				'name'      => 'John Doe',
				'formula'   => '=SUM(A1:A2)',
				'quoted'    => 'Contains "quotes"',
				'comma'     => 'Item 1, Item 2',
				'backslash' => 'C:\\path\\to\\file',
			],
			[
				'name'      => '@username',
				'formula'   => '+1234',
				'quoted'    => "'Single quotes'",
				'comma'     => '-123,45',
				'backslash' => 'Escape \\this',
			],
		];

		// Write to CSV
		Utils\write_csv( $temp_file, $rows, $headers );

		// Rewind file and read contents
		rewind( $temp_file );
		$csv_content = stream_get_contents( $temp_file );

		$this->assertNotFalse( $csv_content );

		// Normalize line endings for cross-platform testing
		$csv_content = str_replace( "\r\n", "\n", $csv_content );

		// Check individual components instead of the exact string
		$this->assertStringContainsString( 'name,formula,quoted,comma,backslash', $csv_content );
		$this->assertStringContainsString( '"John Doe"', $csv_content );
		$this->assertStringContainsString( '\'=SUM(A1:A2)', $csv_content );
		$this->assertStringContainsString( '"Contains ""quotes"""', $csv_content );
		$this->assertStringContainsString( '"Item 1, Item 2"', $csv_content );
		$this->assertStringContainsString( '\'@username', $csv_content );
		$this->assertStringContainsString( '\'Single quotes\'', $csv_content );
		$this->assertStringContainsString( '\'+1234', $csv_content );
		$this->assertStringContainsString( '\'-123,45', $csv_content );
	}

	public function testWriteCsvWithHeadersThatNeedEscaping(): void {
		$temp_file = tmpfile();

		Utils\write_csv(
			$temp_file,
			[
				[
					'@amount' => '42',
					'=total'  => '100',
					'name'    => 'Order',
				],
			],
			[ '@amount', '=total', 'name' ]
		);

		rewind( $temp_file );
		$csv_content = str_replace( "\r\n", "\n", (string) stream_get_contents( $temp_file ) );

		// The header cells are escaped, but the values are still looked up by the original names.
		$this->assertSame( "'@amount,'=total,name\n42,100,Order\n", $csv_content );
	}

	public function testWriteCsvWithoutHeaders(): void {
		// Create a temporary file
		$temp_file = tmpfile();

		// Test data without using headers
		$rows = [
			[ 'John Doe', '=SUM(A1:A2)', 'Contains "quotes"' ],
			[ '@username', '+1234', '-amount' ],
		];

		// Write to CSV without headers
		Utils\write_csv( $temp_file, $rows );

		// Rewind file and read contents
		rewind( $temp_file );
		$csv_content = stream_get_contents( $temp_file );

		$this->assertNotFalse( $csv_content );

		// Normalize line endings for cross-platform testing
		$csv_content = str_replace( "\r\n", "\n", $csv_content );

		// Check individual components instead of the exact string
		$this->assertStringContainsString( '"John Doe"', $csv_content );
		$this->assertStringContainsString( '\'=SUM(A1:A2)', $csv_content );
		$this->assertStringContainsString( '"Contains ""quotes"""', $csv_content );
		$this->assertStringContainsString( '\'@username', $csv_content );
		$this->assertStringContainsString( '\'+1234', $csv_content );
		$this->assertStringContainsString( '\'-amount', $csv_content );
	}

	public function testWriteCsvWithFieldPicking(): void {
		// Create a temporary file
		$temp_file = tmpfile();

		// Test data with additional fields that should be filtered out
		$rows = [
			[
				'id'      => 1,
				'name'    => 'John Doe',
				'email'   => 'john@example.com',
				'formula' => '=HYPERLINK("http://malicious.com")',
				'extra'   => 'Should not appear',
			],
			[
				'id'      => 2,
				'name'    => '@username',
				'email'   => 'user@example.com',
				'formula' => '+1234',
				'extra'   => 'Should not appear',
			],
		];

		// Only include these headers (should filter the rows accordingly)
		$headers = [ 'id', 'name', 'email', 'formula' ];

		// Write to CSV, which should filter fields based on headers
		Utils\write_csv( $temp_file, $rows, $headers );

		// Rewind file and read contents
		rewind( $temp_file );
		$csv_content = stream_get_contents( $temp_file );

		$this->assertNotFalse( $csv_content );

		// Normalize line endings for cross-platform testing
		$csv_content = str_replace( "\r\n", "\n", $csv_content );

		// Check individual components instead of the exact string
		$this->assertStringContainsString( 'id,name,email,formula', $csv_content );
		$this->assertStringContainsString( '1,"John Doe",john@example.com', $csv_content );
		$this->assertStringContainsString( '\'=HYPERLINK', $csv_content );
		$this->assertStringContainsString( '2,\'@username,user@example.com', $csv_content );
		$this->assertStringContainsString( '\'+1234', $csv_content );

		// Make sure 'extra' field is not in the output
		$this->assertStringNotContainsString( 'extra', $csv_content );
		$this->assertStringNotContainsString( 'Should not appear', $csv_content );
	}

	/**
	 * @dataProvider dataValidClassAndMethodPair
	 * @param mixed $pair
	 * @param bool $is_valid
	 */
	#[DataProvider( 'dataValidClassAndMethodPair' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testValidClassAndMethodPair( $pair, $is_valid ): void {
		$this->assertSame( $is_valid, Utils\is_valid_class_and_method_pair( $pair ) );
	}

	public static function dataValidClassAndMethodPair(): array {
		return [
			[ 'string', false ],
			[ [], false ],
			[ [ 'WP_CLI' ], false ],
			[ [ true, false ], false ],
			[ [ 'WP_CLI', 'invalid_method' ], false ],
			[ [ 'Invalid_Class', 'invalid_method' ], false ],
			[ [ 'WP_CLI', 'add_command' ], true ],
			[ [ 'Exception', 'getMessage' ], true ],
		];
	}

	/**
	 * @dataProvider dataFormatBytesString
	 * @param int|float|string $bytes
	 * @param int $decimals
	 * @param string $unit
	 * @param string $expected
	 */
	#[DataProvider( 'dataFormatBytesString' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testFormatBytesString( $bytes, $decimals, $unit, $expected ): void {
		$actual = Utils\format_bytes_string( $bytes, $decimals, $unit );
		$this->assertSame( $expected, $actual, "Failed asserting that format_bytes_string($bytes, $decimals, '$unit') equals '$expected'." );
	}

	public static function dataFormatBytesString(): array {
		return [
			[ 0, 2, '', '0 B' ],
			[ '0', 2, '', '0 B' ],
			[ -0, 2, '', '0 B' ],
			[ 500, 2, '', '500 B' ],
			[ 1000, 2, '', '1 KB' ],
			[ 1500, 2, '', '1.5 KB' ],
			[ 1536, 2, '', '1.54 KB' ],
			[ 1048576, 2, '', '1.05 MB' ],
			[ 1073741824, 2, '', '1.07 GB' ],
			[ 1099511627776, 2, '', '1.1 TB' ],
			[ 1000, 0, 'KB', '1 KB' ],
			[ 1536, 1, '', '1.5 KB' ],
			[ 1048576, 3, '', '1.049 MB' ],
			[ 1000000, 0, 'MB', '1 MB' ],
			[ 1000000000, 0, 'GB', '1 GB' ],
			[ 1000000000000, 0, 'TB', '1 TB' ],
			[ -1000000, 0, 'MB', '-1 MB' ],
			[ -1536, 1, '', '-1.5 KB' ],
			[ 5000, 0, 'FOO', '5 KB' ],
			[ 1.5e26, 0, '', '150 YB' ],
			[ 0.5, 0, '', '0 B' ],
			[ -0.5, 0, '', '0 B' ],
		];
	}

	public function testEscapeshellargPreserveTilde(): void {
		// Test that ~/ prefix is preserved and remainder is escaped
		$this->assertSame( '~/' . escapeshellarg( 'sites/wordpress' ), Utils\escapeshellarg_preserve_tilde( '~/sites/wordpress' ) );
		$this->assertSame( '~/' . escapeshellarg( 'my documents/site' ), Utils\escapeshellarg_preserve_tilde( '~/my documents/site' ) );
		$this->assertSame( '~/' . escapeshellarg( 'path with spaces' ), Utils\escapeshellarg_preserve_tilde( '~/path with spaces' ) );

		// Test edge case: exactly ~/
		$this->assertSame( '~/' . escapeshellarg( '' ), Utils\escapeshellarg_preserve_tilde( '~/' ) );

		// Test that paths without ~/ are fully escaped
		$this->assertSame( escapeshellarg( '/absolute/path' ), Utils\escapeshellarg_preserve_tilde( '/absolute/path' ) );
		$this->assertSame( escapeshellarg( 'relative/path' ), Utils\escapeshellarg_preserve_tilde( 'relative/path' ) );
		$this->assertSame( escapeshellarg( '/path with spaces' ), Utils\escapeshellarg_preserve_tilde( '/path with spaces' ) );

		// Test that lone ~ or ~username patterns are fully escaped (only ~/ is expanded)
		$this->assertSame( escapeshellarg( '~' ), Utils\escapeshellarg_preserve_tilde( '~' ) );
		$this->assertSame( escapeshellarg( '~user' ), Utils\escapeshellarg_preserve_tilde( '~user' ) );
		$this->assertSame( escapeshellarg( '~user/path' ), Utils\escapeshellarg_preserve_tilde( '~user/path' ) );
	}

	public function testHasStdinReturnsFalseForDevNull(): void {
		// Simulate non-interactive environments (cron, atd, puppet exec) where
		// STDIN is connected to /dev/null (NUL on Windows). has_stdin() must return false.
		$null_device = Utils\is_windows() ? 'NUL' : '/dev/null';
		$process     = \WP_CLI\Process::create( $this->buildHasStdinCommand() . ' < ' . $null_device, null, null )->run();

		$this->assertSame( 'false', $process->stdout, $process->stderr );
	}

	public function testHasStdinReturnsTrueForPipedData(): void {
		// Simulate a real pipe with data: has_stdin() must return true.
		$process = \WP_CLI\Process::create( 'echo somedata | ' . $this->buildHasStdinCommand(), null, null )->run();

		$this->assertSame( 'true', $process->stdout, $process->stderr );
	}

	public function testHasStdinReturnsTrueForRedirectedFile(): void {
		$file = tempnam( sys_get_temp_dir(), 'wp-cli-stdin-' );
		$this->assertIsString( $file );

		try {
			file_put_contents( $file, 'somedata' );
			$process = \WP_CLI\Process::create( $this->buildHasStdinCommand() . ' < ' . escapeshellarg( $file ), null, null )->run();

			$this->assertSame( 'true', $process->stdout, $process->stderr );
		} finally {
			unlink( $file );
		}
	}

	public function testHasStdinReturnsFalseForOpenEmptyPipe(): void {
		$stdout_file = tempnam( sys_get_temp_dir(), 'wp-cli-stdin-out-' );
		$stderr_file = tempnam( sys_get_temp_dir(), 'wp-cli-stdin-err-' );
		$this->assertIsString( $stdout_file );
		$this->assertIsString( $stderr_file );

		$pipes = [];
		$proc  = false;

		try {
			$descriptors = [
				0 => [ 'pipe', 'r' ],
				1 => [ 'file', $stdout_file, 'w' ],
				2 => [ 'file', $stderr_file, 'w' ],
			];
			$proc        = Utils\proc_open_compat( $this->buildHasStdinCommand(), $descriptors, $pipes, null, null );
			$this->assertIsResource( $proc );

			// Keep the write end open without writing to ensure has_stdin()
			// returns false without blocking.
			$deadline = microtime( true ) + 10;
			$running  = true;
			while ( $running && microtime( true ) < $deadline ) {
				$status  = proc_get_status( $proc );
				$running = $status['running'];
				if ( $running ) {
					usleep( 10000 );
				}
			}

			if ( $running ) {
				proc_terminate( $proc );
			}
			fclose( $pipes[0] );
			unset( $pipes[0] );
			proc_close( $proc );
			$proc = false;

			$this->assertFalse( $running, 'has_stdin() blocked on an open empty pipe.' );
			$this->assertSame( 'false', (string) file_get_contents( $stdout_file ), (string) file_get_contents( $stderr_file ) );
		} finally {
			if ( isset( $pipes[0] ) && is_resource( $pipes[0] ) ) {
				fclose( $pipes[0] );
			}
			if ( is_resource( $proc ) ) {
				proc_close( $proc );
			}
			unlink( $stdout_file );
			unlink( $stderr_file );
		}
	}

	public function testHasStdinReturnsFalseForEmptyRedirectedFile(): void {
		$file = tempnam( sys_get_temp_dir(), 'wp-cli-stdin-' );
		$this->assertIsString( $file );

		try {
			$process = \WP_CLI\Process::create( $this->buildHasStdinCommand() . ' < ' . escapeshellarg( $file ), null, null )->run();

			$this->assertSame( 'false', $process->stdout, $process->stderr );
		} finally {
			unlink( $file );
		}
	}

	public function testHasStdinReturnsTrueForProcFileOnLinux(): void {
		if ( Utils\is_windows() || ! is_readable( '/proc/version' ) ) {
			$this->markTestSkipped( 'Only applicable on systems with readable /proc/version.' );
		}

		$php      = Utils\get_php_binary();
		$root     = WP_CLI_ROOT;
		$autoload = defined( 'WP_CLI_VENDOR_DIR' ) && file_exists( WP_CLI_VENDOR_DIR . '/autoload.php' )
			? WP_CLI_VENDOR_DIR . '/autoload.php'
			: $root . '/vendor/autoload.php';
		$code     = sprintf(
			"require %s; require %s; echo ( WP_CLI\\Utils\\has_stdin() ? 'true' : 'false' ) . \"\\n\" . stream_get_contents( STDIN );",
			var_export( $autoload, true ),
			var_export( $root . '/php/utils.php', true )
		);
		$cmd      = escapeshellarg( $php ) . ' -r ' . escapeshellarg( $code ) . ' < /proc/version';
		$process  = \WP_CLI\Process::create( $cmd, null, null )->run();
		$expected = "true\n" . (string) file_get_contents( '/proc/version' );

		$this->assertSame( $expected, $process->stdout, $process->stderr );
	}

	public function testHasStdinReturnsFalseForClosedEmptyPipeOnWindows(): void {
		if ( ! Utils\is_windows() ) {
			$this->markTestSkipped( 'On Unix, stream_select() reports EOF on a closed empty pipe as readable.' );
		}

		// Process::run() on Windows attaches a pipe to STDIN and closes it immediately.
		$process = \WP_CLI\Process::create( $this->buildHasStdinCommand(), null, null )->run();

		$this->assertSame( 'false', $process->stdout, $process->stderr );
	}

	public function testGetSqlDumpAndCheckCommandsDoNotNeedWhich(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'PATH lookup of executables is only used on Unix-like systems.' );
		}

		$base = sys_get_temp_dir() . '/wp-cli-no-which-' . uniqid();
		mkdir( $base );
		foreach ( [ 'mysqldump', 'mysqlcheck' ] as $name ) {
			file_put_contents( "$base/$name", "#!/bin/sh\necho 'Ver 8.0'\n" );
			chmod( "$base/$name", 0755 );
		}

		$php      = PHP_BINARY;
		$autoload = defined( 'WP_CLI_VENDOR_DIR' ) && file_exists( WP_CLI_VENDOR_DIR . '/autoload.php' )
			? WP_CLI_VENDOR_DIR . '/autoload.php'
			: WP_CLI_ROOT . '/vendor/autoload.php';
		$code     = sprintf(
			'require %s; require %s; echo WP_CLI\Utils\get_sql_dump_command(), "\n", WP_CLI\Utils\get_sql_check_command();',
			var_export( $autoload, true ),
			var_export( WP_CLI_ROOT . '/php/utils.php', true )
		);

		try {
			$process = \WP_CLI\Process::create( escapeshellarg( $php ) . ' -r ' . escapeshellarg( $code ), null, [ 'PATH' => $base ] )->run();
			$this->assertSame( "$base/mysqldump\n$base/mysqlcheck", $process->stdout );
		} finally {
			unlink( "$base/mysqldump" );
			unlink( "$base/mysqlcheck" );
			rmdir( $base );
		}
	}

	public function testGetSuggestionUsesDistance(): void {
		$options = [ 'user_pass', 'user_email', 'first_name' ];

		$this->assertSame( 'user_pass', Utils\get_suggestion( 'user-pass', $options ) );
		$this->assertSame( '', Utils\get_suggestion( 'acme_crm_id', $options ) );
	}

	/**
	 * The alias map is command vocabulary and is applied regardless of the
	 * threshold, so callers matching parameter names can opt out of it.
	 */
	public function testGetSuggestionAliasMapCanBeDisabled(): void {
		$options = [ 'locale', 'user_pass', 'role' ];

		// 'language' is 6 edits from 'locale', but the alias map matches it.
		$this->assertSame( 'locale', Utils\get_suggestion( 'language', $options ) );
		$this->assertSame( 'locale', Utils\get_suggestion( 'language', $options, 2, true ) );
		$this->assertSame( '', Utils\get_suggestion( 'language', $options, 2, false ) );
	}

	public function testGetSuggestionAliasMapDisabledKeepsCloseMatches(): void {
		$options = [ 'locale', 'user_pass', 'role' ];

		$this->assertSame( 'locale', Utils\get_suggestion( 'locail', $options, 2, false ) );
	}

	private function buildHasStdinCommand(): string {
		$php      = Utils\get_php_binary();
		$root     = WP_CLI_ROOT;
		$autoload = defined( 'WP_CLI_VENDOR_DIR' ) && file_exists( WP_CLI_VENDOR_DIR . '/autoload.php' )
			? WP_CLI_VENDOR_DIR . '/autoload.php'
			: $root . '/vendor/autoload.php';
		$code     = sprintf(
			"require %s; require %s; echo WP_CLI\\Utils\\has_stdin() ? 'true' : 'false';",
			var_export( $autoload, true ),
			var_export( $root . '/php/utils.php', true )
		);

		return escapeshellarg( $php ) . ' -r ' . escapeshellarg( $code );
	}

	public function testFindExecutable(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'PATH lookup of executables is only used on Unix-like systems.' );
		}

		$base = sys_get_temp_dir() . '/wp-cli-find-executable-' . uniqid();
		mkdir( "$base/not-executable", 0777, true );
		mkdir( "$base/executable" );
		file_put_contents( "$base/not-executable/wp-cli-test-binary", '' );
		file_put_contents( "$base/executable/wp-cli-test-binary", "#!/bin/sh\n" );
		chmod( "$base/not-executable/wp-cli-test-binary", 0644 );
		chmod( "$base/executable/wp-cli-test-binary", 0755 );

		$path = getenv( 'PATH' );
		// Includes an empty entry, which must be skipped rather than resolved to the current directory.
		putenv( "PATH=$base/not-executable::$base/executable" );

		try {
			$this->assertSame( "$base/executable/wp-cli-test-binary", Utils\find_executable( 'wp-cli-test-binary' ) );
			$this->assertSame( '', Utils\find_executable( 'wp-cli-test-binary-that-does-not-exist' ) );
		} finally {
			putenv( false === $path ? 'PATH' : "PATH=$path" );
			unlink( "$base/not-executable/wp-cli-test-binary" );
			unlink( "$base/executable/wp-cli-test-binary" );
			rmdir( "$base/not-executable" );
			rmdir( "$base/executable" );
			rmdir( $base );
		}
	}

	public function testGetBinaryVersionOutputRunsBinaryOnce(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Uses a shell script as a fake binary.' );
		}

		$base    = sys_get_temp_dir() . '/wp-cli-binary-version-' . uniqid();
		$counter = "$base/calls";
		mkdir( $base );
		file_put_contents( "$base/fake-mysql", "#!/bin/sh\necho call >> " . escapeshellarg( $counter ) . "\necho 'fake-mysql  Ver 1.0'\n" );
		file_put_contents( "$base/failing-mysql", "#!/bin/sh\nexit 1\n" );
		chmod( "$base/fake-mysql", 0755 );
		chmod( "$base/failing-mysql", 0755 );

		try {
			$this->assertSame( "fake-mysql  Ver 1.0\n", Utils\get_binary_version_output( "$base/fake-mysql" ) );
			$this->assertSame( "fake-mysql  Ver 1.0\n", Utils\get_binary_version_output( "$base/fake-mysql" ) );
			$this->assertSame( "call\n", file_get_contents( $counter ) );
			$this->assertNull( Utils\get_binary_version_output( "$base/failing-mysql" ) );
		} finally {
			array_map( 'unlink', glob( "$base/*" ) ?: [] );
			rmdir( $base );
		}
	}
}
