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

		$expected = ' --no-color --no-trust-project-config';
		$input    = [
			'color'                => false,
			'trust-project-config' => [ false ],
		];
		$actual   = Utils\assoc_args_to_str( $input );
		$this->assertSame( $expected, $actual );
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

	public function testCheckProjectConfigTrustEmptyDirectives(): void {
		$this->assertTrue( Utils\check_project_config_trust( '/path/wp-cli.yml', [] ) );
		$this->assertTrue( Utils\check_project_config_trust( '', [ 'echo 1;' ] ) );
	}

	public function testCheckProjectConfigTrustWithYesFlagDoesNotBypass(): void {
		$old_assoc_args = $this->setRunnerProperty( 'assoc_args', [ 'yes' => true ] );

		try {
			$this->withTrustTestEnvironment(
				function ( Loggers\Execution $logger ) {
					// Passing --yes MUST NOT grant trust in non-interactive mode.
					$this->assertFalse( Utils\check_project_config_trust( '/path/wp-cli.yml', [ 'exec: echo 1;' ] ) );
					$this->assertStringContainsString( 'Warning: Untrusted project configuration file', $logger->stderr );
					$this->assertStringContainsString( 'will become an error in WP-CLI 4.0.0', $logger->stderr );
					$this->assertFalse( getenv( 'WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS' ) );
				}
			);
		} finally {
			$this->setRunnerProperty( 'assoc_args', $old_assoc_args );
		}
	}

	public function testCheckProjectConfigTrustEnvironmentVariable(): void {
		$env_key = 'WP_CLI_TRUST_PROJECT_CONFIG';

		$this->withTrustTestEnvironment(
			function () use ( $env_key ) {
				putenv( "{$env_key}=true" );
				$this->assertTrue( Utils\check_project_config_trust( '/path/wp-cli.yml', [ 'echo 1;' ] ) );

				putenv( "{$env_key}=/some/path/wp-cli.yml" );
				$this->assertTrue( Utils\check_project_config_trust( '/some/path/wp-cli.yml', [ 'echo 1;' ] ) );

				putenv( "{$env_key}=false" );
				$this->expectException( ExitException::class );
				Utils\check_project_config_trust( '/path/wp-cli.yml', [ 'echo 1;' ] );
			}
		);
	}

	public function testCheckProjectConfigTrustSaveJsonStoreAndContentHash(): void {
		$temp_dir  = $this->makeTempDir( 'test-trust-json' );
		$temp_yaml = $temp_dir . '/wp-cli.yml';
		file_put_contents( $temp_yaml, "exec:\n  - echo 1;\n" );

		$temp_global_config = $temp_dir . '/config.yml';
		file_put_contents( $temp_global_config, '' );

		try {
			$this->withTrustTestEnvironment(
				function ( Loggers\Execution $logger ) use ( $temp_dir, $temp_yaml, $temp_global_config ) {
					putenv( "WP_CLI_CONFIG_PATH={$temp_global_config}" );

					// Save trust for temp_yaml.
					$this->assertTrue( Utils\save_path_to_global_trust_config( $temp_yaml ) );

					$json_file = $temp_dir . '/trusted-configs.json';
					$this->assertFileExists( $json_file );

					$json_data = json_decode( (string) file_get_contents( $json_file ), true );
					$canonical = realpath( $temp_yaml );
					$this->assertIsString( $canonical );
					$this->assertIsArray( $json_data );
					$this->assertArrayHasKey( $canonical, $json_data );
					$expected_hash = hash_file( 'sha256', $canonical );
					$this->assertSame( $expected_hash, $json_data[ $canonical ] );

					// Should be trusted since hash matches.
					$this->assertTrue( Utils\check_project_config_trust( $temp_yaml, [ 'exec: echo 1;' ] ) );

					// Modify file content to trigger hash mismatch.
					file_put_contents( $temp_yaml, "exec:\n  - echo 'MALICIOUS';\n" );

					// Modified file should warn and return false non-interactively in 3.x.
					$this->assertFalse( Utils\check_project_config_trust( $temp_yaml, [ 'exec: echo MALICIOUS;' ] ) );
					$this->assertStringContainsString( 'Warning: Project configuration file', $logger->stderr );
					$this->assertStringContainsString( 'has been modified since it was trusted', $logger->stderr );
					$this->assertStringContainsString( '- exec: echo MALICIOUS;', $logger->stderr );
					$this->assertStringContainsString( 'will become an error in WP-CLI 4.0.0', $logger->stderr );
				}
			);
		} finally {
			// Unlink any remaining files in temp_dir before rmdir.
			$files = glob( $temp_dir . '/*' );
			if ( is_array( $files ) ) {
				foreach ( $files as $file ) {
					if ( is_file( $file ) ) {
						unlink( $file );
					}
				}
			}
			rmdir( $temp_dir );
		}
	}

	/**
	 * Run a callback with WP_CLI exits captured, a throwaway logger, non-interactive
	 * mode forced, and all trust-related environment variables and runner settings
	 * isolated and restored afterward.
	 *
	 * @param callable(Loggers\Execution): void $callback
	 */
	private function withTrustTestEnvironment( callable $callback ): void {
		$class_wp_cli_capture_exit = new ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$class_wp_cli_capture_exit->setAccessible( true );
		}
		$prev_capture_exit = $class_wp_cli_capture_exit->getValue();
		$class_wp_cli_capture_exit->setValue( null, true );
		$prev_logger = WP_CLI::get_logger();
		$logger      = new Loggers\Execution();
		WP_CLI::set_logger( $logger );

		$prev_sources       = $this->setRunnerProperty(
			'trust_config_sources',
			[
				'global' => [],
				'system' => [],
			]
		);
		$prev_trusted_quiet = $this->setRunnerProperty( 'trusted_quiet', false );
		$prev_arguments     = $this->setRunnerProperty( 'arguments', [] );
		$prev_runtime       = $this->setRunnerProperty( 'runtime_config', [] );
		if ( is_array( $prev_runtime ) ) {
			$clean_runtime = $prev_runtime;
			unset( $clean_runtime['trust-project-config'], $clean_runtime['quiet'] );
			$this->setRunnerProperty( 'runtime_config', $clean_runtime );
		}

		$old_env           = getenv( 'WP_CLI_TRUST_PROJECT_CONFIG' );
		$old_approvals     = getenv( 'WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS' );
		$had_env_approvals = array_key_exists( 'WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS', $_ENV );
		$old_env_approvals = $had_env_approvals ? $_ENV['WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS'] : null;
		$old_warned        = getenv( 'WP_CLI_TRUST_PROJECT_CONFIG_WARNED' );
		$had_env_warned    = array_key_exists( 'WP_CLI_TRUST_PROJECT_CONFIG_WARNED', $_ENV );
		$old_env_warned    = $had_env_warned ? $_ENV['WP_CLI_TRUST_PROJECT_CONFIG_WARNED'] : null;
		$old_config_path   = getenv( 'WP_CLI_CONFIG_PATH' );
		$old_shell_pipe    = getenv( 'SHELL_PIPE' );

		putenv( 'WP_CLI_TRUST_PROJECT_CONFIG' );
		putenv( 'WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS' );
		unset( $_ENV['WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS'] );
		putenv( 'WP_CLI_TRUST_PROJECT_CONFIG_WARNED' );
		unset( $_ENV['WP_CLI_TRUST_PROJECT_CONFIG_WARNED'] );
		// Point at a non-existent path so a developer's real trust store cannot affect tests.
		putenv( 'WP_CLI_CONFIG_PATH=' . Utils\get_temp_dir() . 'wp-cli-trust-isolated-' . uniqid() . '/config.yml' );
		// Force non-interactive mode so tests never block on STDIN when run from a TTY.
		putenv( 'SHELL_PIPE=1' );

		try {
			$callback( $logger );
		} finally {
			$class_wp_cli_capture_exit->setValue( null, $prev_capture_exit );
			WP_CLI::set_logger( $prev_logger );
			$this->setRunnerProperty( 'trust_config_sources', $prev_sources );
			$this->setRunnerProperty( 'trusted_quiet', $prev_trusted_quiet );
			$this->setRunnerProperty( 'arguments', $prev_arguments );
			$this->setRunnerProperty( 'runtime_config', $prev_runtime );
			putenv( false !== $old_env ? "WP_CLI_TRUST_PROJECT_CONFIG={$old_env}" : 'WP_CLI_TRUST_PROJECT_CONFIG' );
			putenv( false !== $old_approvals ? "WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS={$old_approvals}" : 'WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS' );
			if ( $had_env_approvals ) {
				$_ENV['WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS'] = $old_env_approvals;
			} else {
				unset( $_ENV['WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS'] );
			}
			putenv( false !== $old_warned ? "WP_CLI_TRUST_PROJECT_CONFIG_WARNED={$old_warned}" : 'WP_CLI_TRUST_PROJECT_CONFIG_WARNED' );
			if ( $had_env_warned ) {
				$_ENV['WP_CLI_TRUST_PROJECT_CONFIG_WARNED'] = $old_env_warned;
			} else {
				unset( $_ENV['WP_CLI_TRUST_PROJECT_CONFIG_WARNED'] );
			}
			putenv( false !== $old_config_path ? "WP_CLI_CONFIG_PATH={$old_config_path}" : 'WP_CLI_CONFIG_PATH' );
			putenv( false !== $old_shell_pipe ? "SHELL_PIPE={$old_shell_pipe}" : 'SHELL_PIPE' );
		}
	}

	/**
	 * Create a fresh, private temporary directory.
	 */
	private function makeTempDir( string $prefix ): string {
		$dir = Utils\get_temp_dir() . $prefix . '-' . uniqid();
		$this->assertTrue( mkdir( $dir, 0700, true ), "Could not create temporary directory {$dir}." );

		return $dir;
	}

	/**
	 * Assert the permission bits of a file or directory.
	 */
	private function assertFileMode( string $expected, string $path ): void {
		clearstatcache( true, $path );
		$perms = fileperms( $path );
		$this->assertNotFalse( $perms, "Could not read the permissions of {$path}." );
		$this->assertSame( $expected, substr( sprintf( '%o', $perms ), -4 ), "Unexpected permissions on {$path}." );
	}

	/**
	 * Replace a private property of the runner and return its previous value.
	 *
	 * @param string $property
	 * @param mixed  $value
	 * @return mixed
	 */
	private function setRunnerProperty( string $property, $value ) {
		$runner   = WP_CLI::get_runner();
		$ref_prop = new ReflectionProperty( $runner, $property );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$ref_prop->setAccessible( true );
		}
		$previous = $ref_prop->getValue( $runner );
		$ref_prop->setValue( $runner, $value );

		return $previous;
	}

	/**
	 * @return array<string, array{0: mixed, 1: bool|array<int, string>}>
	 */
	public static function dataNormaliseTrustSetting(): array {
		return [
			'bool true'                    => [ true, true ],
			'bool false'                   => [ false, false ],
			'string true'                  => [ 'true', true ],
			'string yes'                   => [ 'YES', true ],
			'string 1'                     => [ '1', true ],
			'string false'                 => [ 'false', false ],
			'string no'                    => [ 'no', false ],
			'string 0'                     => [ '0', false ],
			'null'                         => [ null, [] ],
			'empty string'                 => [ '', [] ],
			'lone comma'                   => [ ',', [] ],
			'trailing comma'               => [ '/a,', [ '/a' ] ],
			'comma list'                   => [ '/a, /b', [ '/a', '/b' ] ],
			'comma list with false'        => [ '/a, false', false ],
			'comma list true and false'    => [ 'true, false', false ],
			'comma list with true'         => [ '/a, true', true ],
			'quoted path with comma'       => [ '"/srv/acme,inc"', [ '/srv/acme,inc' ] ],
			'quoted path in list'          => [ '"/srv/acme,inc", /srv/other', [ '/srv/acme,inc', '/srv/other' ] ],
			'quoted path escaped quote'    => [ '"/srv/a""b,c"', [ '/srv/a"b,c' ] ],
			'quoted empty string'          => [ '""', [] ],
			'unterminated quote dropped'   => [ '"/srv/acme,inc', [] ],
			'trailing junk after quote'    => [ '"/srv/a"junk, /srv/b', [ '/srv/b' ] ],
			'windows trailing backslash'   => [ 'C:\\site1\\,C:\\site2', [ 'C:\\site1\\', 'C:\\site2' ] ],
			'array with empty entry'       => [ [ '', '/a' ], [ '/a' ] ],
			'array with false entry'       => [ [ false ], false ],
			'true and false'               => [ [ true, false ], false ],
			'false and true'               => [ [ 'false', true ], false ],
			'path and false'               => [ [ '/a', 'false' ], false ],
			'path and true'                => [ [ '/a', true ], true ],
			'nested arrays'                => [ [ [ '/a' ], '/b' ], [ '/a', '/b' ] ],
			'duplicate paths'              => [ [ '/a', '/a' ], [ '/a' ] ],
			'unrecognised scalar is empty' => [ 1.5, [] ],
		];
	}

	/**
	 * @dataProvider dataNormaliseTrustSetting
	 * @param mixed                    $setting
	 * @param bool|array<int, string> $expected
	 */
	#[DataProvider( 'dataNormaliseTrustSetting' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testNormaliseTrustSetting( $setting, $expected ): void {
		$this->assertSame( $expected, Utils\normalise_trust_setting( $setting ) );
	}

	public function testNormaliseTrustSettingWithoutSplittingPreservesCommas(): void {
		$this->assertSame(
			[ '/srv/acme,inc', '/srv/other ', ' /srv/leading' ],
			Utils\normalise_trust_setting( [ '/srv/acme,inc', '/srv/other ', ' /srv/leading', '   ' ], false )
		);
		$this->assertFalse( Utils\normalise_trust_setting( [ '/srv/acme,inc', ' false ' ], false ) );
	}

	public function testNormaliseTrustPathKeepsSymlinkedConfigFilesApart(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Symlinks are not reliably available on Windows.' );
		}

		$temp_dir = $this->makeTempDir( 'wp-cli-trust-path' );
		mkdir( "{$temp_dir}/safe" );
		mkdir( "{$temp_dir}/evil" );
		file_put_contents( "{$temp_dir}/safe/wp-cli.yml", "require:\n  - bootstrap.php\n" );
		symlink( "{$temp_dir}/safe/wp-cli.yml", "{$temp_dir}/evil/wp-cli.yml" );

		$real_temp_dir = realpath( $temp_dir );

		try {
			$this->assertSame( "{$real_temp_dir}/safe/wp-cli.yml", Utils\normalise_trust_path( "{$temp_dir}/safe/wp-cli.yml" ) );
			$this->assertSame( "{$real_temp_dir}/evil/wp-cli.yml", Utils\normalise_trust_path( "{$temp_dir}/evil/wp-cli.yml" ) );
			$this->assertSame( "{$real_temp_dir}/safe", Utils\normalise_trust_path( "{$temp_dir}/safe/" ) );
			$this->assertSame( '', Utils\normalise_trust_path( '' ) );
			$this->assertSame( '/wp-cli.yml', Utils\normalise_trust_path( '/wp-cli.yml' ) );
			$this->assertSame( '/does/not/exist/wp-cli.yml', Utils\normalise_trust_path( '/does/not/exist/wp-cli.yml' ) );

			$old_home = getenv( 'HOME' );
			putenv( "HOME={$temp_dir}" );
			try {
				$this->assertSame( "{$real_temp_dir}/safe", Utils\normalise_trust_path( '~/safe' ) );
			} finally {
				putenv( false !== $old_home ? "HOME={$old_home}" : 'HOME' );
			}
		} finally {
			unlink( "{$temp_dir}/evil/wp-cli.yml" );
			unlink( "{$temp_dir}/safe/wp-cli.yml" );
			rmdir( "{$temp_dir}/evil" );
			rmdir( "{$temp_dir}/safe" );
			rmdir( $temp_dir );
		}
	}

	public function testNormaliseTrustPathPreservesWhitespaceInLoadedPaths(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Trailing spaces in filenames are not supported on Windows.' );
		}

		$temp_dir      = $this->makeTempDir( 'wp-cli-trust-ws' );
		$spaced_dir    = "{$temp_dir}/project ";
		$spaced_base   = "{$spaced_dir}/base.yml ";
		$project       = "{$spaced_dir}/wp-cli.yml";
		$global_list   = "{$temp_dir}/global-list.yml";
		$global_scalar = "{$temp_dir}/global-scalar.yml";
		mkdir( $spaced_dir );
		file_put_contents( $spaced_base, "exec:\n  - echo 1;\n" );
		file_put_contents( $project, "_:\n  inherit: \"base.yml \"\n" );
		file_put_contents( $global_list, "trust-project-config:\n  - \"project \"\n  - \"   \"\n" );
		file_put_contents( $global_scalar, "trust-project-config: '\"{$spaced_dir}\"'\n" );

		$real_temp_dir = realpath( $temp_dir );
		$this->assertNotFalse( $real_temp_dir );

		$prev_sources = $this->setRunnerProperty( 'trust_config_sources', [ 'global' => [], 'system' => [] ] );

		try {
			$this->assertSame( "{$real_temp_dir}/project ", Utils\normalise_trust_path( $spaced_dir ) );
			$this->assertSame( "{$real_temp_dir}/project /base.yml ", Utils\normalise_trust_path( $spaced_base ) );

			$configurator = new \WP_CLI\Configurator( WP_CLI_ROOT . '/php/config-spec.php' );
			$snapshot     = [];
			$loaded_files = $configurator->merge_yml( $project, null, [], $snapshot );

			$this->assertSame(
				[
					"{$real_temp_dir}/project /base.yml ",
					"{$real_temp_dir}/project /wp-cli.yml",
				],
				$loaded_files
			);

			$snapshot_hash = Utils\hash_project_config_snapshot( $snapshot );
			$disk_hash     = Utils\hash_project_config_files( $loaded_files );
			$this->assertNotSame( '', $snapshot_hash );
			$this->assertSame( $snapshot_hash, $disk_hash );

			// Quoted trust settings preserve trailing whitespace and match the normalised directory.
			$trust_key = Utils\normalise_trust_path( $project );
			$parsed    = Utils\normalise_trust_setting( "\"{$spaced_dir}\"" );
			$this->assertIsArray( $parsed );
			$this->assertTrue( Utils\trust_paths_match( $parsed, $trust_key, dirname( $trust_key ) ) );

			// Config-file entries (YAML list and inner-quoted scalar) preserve trailing spaces too.
			foreach ( [ $global_list, $global_scalar ] as $global_file ) {
				$global_configurator = new \WP_CLI\Configurator( WP_CLI_ROOT . '/php/config-spec.php' );
				$global_configurator->merge_yml( $global_file );
				$global_values = $global_configurator->to_array()[0]['trust-project-config'];
				$this->assertSame( [ $spaced_dir ], $global_values );

				$this->withTrustTestEnvironment(
					function () use ( $project, $loaded_files, $snapshot_hash, $global_values ) {
						$this->setRunnerProperty(
							'trust_config_sources',
							[
								'global' => $global_values,
								'system' => [],
							]
						);
						$this->assertTrue(
							Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ], 'exec', $loaded_files, $snapshot_hash )
						);
					}
				);
			}
		} finally {
			$this->setRunnerProperty( 'trust_config_sources', $prev_sources );
			unlink( $global_scalar );
			unlink( $global_list );
			unlink( $project );
			unlink( $spaced_base );
			rmdir( $spaced_dir );
			rmdir( $temp_dir );
		}
	}

	public function testHashProjectConfigFilesCoversTheInheritChain(): void {
		$temp_dir = $this->makeTempDir( 'wp-cli-trust-hash' );
		$base     = "{$temp_dir}/base.yml";
		$project  = "{$temp_dir}/wp-cli.yml";
		file_put_contents( $base, "exec:\n  - echo 1;\n" );
		file_put_contents( $project, "_:\n  inherit: base.yml\n" );

		try {
			$this->assertSame( hash_file( 'sha256', $project ), Utils\hash_project_config_files( [ $project ] ) );

			$chain_hash = Utils\hash_project_config_files( [ $base, $project ] );
			$this->assertNotSame( '', $chain_hash );
			$this->assertNotSame( hash_file( 'sha256', $project ), $chain_hash );

			file_put_contents( $base, "exec:\n  - echo 2;\n" );
			$this->assertNotSame( $chain_hash, Utils\hash_project_config_files( [ $base, $project ] ) );

			$this->assertSame( '', Utils\hash_project_config_files( [ $project, "{$temp_dir}/missing.yml" ] ) );
			$this->assertSame( '', Utils\hash_project_config_files( [] ) );
		} finally {
			unlink( $base );
			unlink( $project );
			rmdir( $temp_dir );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function dataPromptProjectConfigTrust(): array {
		return [
			'a'         => [ "a\n", 'a' ],
			'always'    => [ "ALWAYS\n", 'a' ],
			'y'         => [ "y\n", 'y' ],
			'yes'       => [ " yes \n", 'y' ],
			'n'         => [ "n\n", 'n' ],
			'empty'     => [ "\n", 'n' ],
			'garbage'   => [ "whatever\n", 'n' ],
			'eof'       => [ '', 'n' ],
			'yes later' => [ "\ny\n", 'n' ],
		];
	}

	/**
	 * @dataProvider dataPromptProjectConfigTrust
	 */
	#[DataProvider( 'dataPromptProjectConfigTrust' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testPromptProjectConfigTrust( string $input, string $expected ): void {
		$in  = fopen( 'php://memory', 'w+' );
		$out = fopen( 'php://memory', 'w+' );
		$this->assertIsResource( $in );
		$this->assertIsResource( $out );
		fwrite( $in, $input );
		rewind( $in );

		$answer = Utils\prompt_project_config_trust( '/path/wp-cli.yml', [ "exec: echo \"\e[31mred\e[0m\";" ], true, $in, $out );

		rewind( $out );
		$prompt = (string) stream_get_contents( $out );
		fclose( $in );
		fclose( $out );

		$this->assertSame( $expected, $answer );
		$this->assertStringContainsString( 'has been modified since it was trusted', $prompt );
		$this->assertStringContainsString( "Project configuration '/path/wp-cli.yml' contains directive(s) that require trust:", $prompt );
		$this->assertStringContainsString( '[y/n/a]', $prompt );
		// Control characters in directives are escaped before they reach the terminal.
		$this->assertStringContainsString( '\\033[31mred\\033[0m', $prompt );
		$this->assertStringNotContainsString( "\e[31m", $prompt );
	}

	public function testCheckProjectConfigTrustConfigSourcePrecedence(): void {
		$temp_dir = $this->makeTempDir( 'wp-cli-trust-sources' );
		$project  = "{$temp_dir}/wp-cli.yml";
		file_put_contents( $project, "exec:\n  - echo 1;\n" );

		$prev_sources = $this->setRunnerProperty( 'trust_config_sources', [ 'global' => [], 'system' => [] ] );
		$prev_runtime = $this->setRunnerProperty( 'runtime_config', [] );

		try {
			$this->withTrustTestEnvironment(
				function ( Loggers\Execution $logger ) use ( $project, $temp_dir ) {
					// The global config overrides the system config.
					$this->setRunnerProperty( 'trust_config_sources', [ 'global' => [ false ], 'system' => [ true ] ] );
					try {
						Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] );
						$this->fail( 'Expected a system-wide true to be overridden by a global false.' );
					} catch ( ExitException $e ) {
						$this->assertStringContainsString( 'rejected by trust-project-config setting in global config', $logger->stderr );
					}

					$this->setRunnerProperty( 'trust_config_sources', [ 'global' => [ true ], 'system' => [ false ] ] );
					$this->assertTrue( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );

					// A global path list that does not match falls through to the system config.
					$this->setRunnerProperty( 'trust_config_sources', [ 'global' => [ '/some/other/project' ], 'system' => [ true ] ] );
					$this->assertTrue( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );

					$this->setRunnerProperty( 'trust_config_sources', [ 'global' => [ '/some/other/project' ], 'system' => [ 'false' ] ] );
					try {
						Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] );
						$this->fail( 'Expected a non-matching global path list to fall through to the system false.' );
					} catch ( ExitException $e ) {
						$this->assertStringContainsString( 'rejected by trust-project-config setting in system config', $logger->stderr );
					}

					// A matching global path wins over a system false, for the file and for its directory.
					$this->setRunnerProperty( 'trust_config_sources', [ 'global' => [ $project ], 'system' => [ false ] ] );
					$this->assertTrue( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );
					$this->setRunnerProperty( 'trust_config_sources', [ 'global' => [ $temp_dir ], 'system' => [ false ] ] );
					$this->assertTrue( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );

					// The command line wins over both config files.
					$this->setRunnerProperty( 'trust_config_sources', [ 'global' => [ true ], 'system' => [ true ] ] );
					$this->setRunnerProperty( 'runtime_config', [ 'trust-project-config' => [ 'false' ] ] );
					try {
						Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] );
						$this->fail( 'Expected --trust-project-config=false to override the config files.' );
					} catch ( ExitException $e ) {
						$this->assertStringContainsString( 'rejected by --trust-project-config', $logger->stderr );
					}

					$this->setRunnerProperty( 'trust_config_sources', [ 'global' => [ false ], 'system' => [ false ] ] );
					$this->setRunnerProperty( 'runtime_config', [ 'trust-project-config' => [ true ] ] );
					$this->assertTrue( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );
				}
			);
		} finally {
			$this->setRunnerProperty( 'trust_config_sources', $prev_sources );
			$this->setRunnerProperty( 'runtime_config', $prev_runtime );
			unlink( $project );
			rmdir( $temp_dir );
		}
	}

	public function testCheckProjectConfigTrustIgnoresEmptyPathEntries(): void {
		$temp_dir = $this->makeTempDir( 'wp-cli-trust-empty' );
		$project  = "{$temp_dir}/wp-cli.yml";
		file_put_contents( $project, "exec:\n  - echo 1;\n" );

		$prev_runtime = $this->setRunnerProperty( 'runtime_config', [] );
		$prev_cwd     = getcwd();
		chdir( $temp_dir );

		try {
			$this->withTrustTestEnvironment(
				function ( Loggers\Execution $logger ) use ( $project ) {
					// `--trust-project-config=` used to resolve to the current directory.
					$this->setRunnerProperty( 'runtime_config', [ 'trust-project-config' => [ '' ] ] );
					$this->assertFalse( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );
					$this->assertStringContainsString( 'Warning: Untrusted project configuration file', $logger->stderr );

					$logger->stderr = '';
					putenv( 'WP_CLI_TRUST_PROJECT_CONFIG_WARNED' );
					unset( $_ENV['WP_CLI_TRUST_PROJECT_CONFIG_WARNED'] );
					$this->setRunnerProperty( 'runtime_config', [] );
					putenv( 'WP_CLI_TRUST_PROJECT_CONFIG=/does/not/exist,' );
					$this->assertFalse( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );
					$this->assertStringContainsString( 'Warning: Untrusted project configuration file', $logger->stderr );
				}
			);
		} finally {
			$this->setRunnerProperty( 'runtime_config', $prev_runtime );
			if ( false !== $prev_cwd ) {
				chdir( $prev_cwd );
			}
			unlink( $project );
			rmdir( $temp_dir );
		}
	}

	public function testCheckProjectConfigTrustNonInteractiveWarningListsDirectives(): void {
		$temp_dir = $this->makeTempDir( 'wp-cli-trust-message' );
		$project  = "{$temp_dir}/wp-cli.yml";
		file_put_contents( $project, "exec:\n  - echo 1;\n" );

		try {
			$this->withTrustTestEnvironment(
				function ( Loggers\Execution $logger ) use ( $project ) {
					$this->assertFalse( Utils\check_project_config_trust( $project, [ 'exec: echo 1;', "require: /tmp/\e[31mx\e[0m.php" ] ) );
					$this->assertStringContainsString( 'Warning: Untrusted project configuration file', $logger->stderr );
					$this->assertStringContainsString( '- exec: echo 1;', $logger->stderr );
					$this->assertStringContainsString( '- require: /tmp/\\033[31mx\\033[0m.php', $logger->stderr );
					$this->assertStringContainsString( '--trust-project-config', $logger->stderr );
					$this->assertStringContainsString( 'WP_CLI_TRUST_PROJECT_CONFIG', $logger->stderr );
					$this->assertStringContainsString( 'will become an error in WP-CLI 4.0.0', $logger->stderr );
					$this->assertFalse( getenv( 'WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS' ) );
				}
			);
		} finally {
			unlink( $project );
			rmdir( $temp_dir );
		}
	}

	public function testCheckProjectConfigTrustStoreCoversInheritedFiles(): void {
		$temp_dir = $this->makeTempDir( 'wp-cli-trust-inherit' );
		$base     = "{$temp_dir}/base.yml";
		$project  = "{$temp_dir}/wp-cli.yml";
		$global   = "{$temp_dir}/config.yml";
		file_put_contents( $base, "exec:\n  - echo 1;\n" );
		file_put_contents( $project, "_:\n  inherit: base.yml\n" );
		file_put_contents( $global, '' );

		try {
			$this->withTrustTestEnvironment(
				function ( Loggers\Execution $logger ) use ( $base, $project, $global ) {
					putenv( "WP_CLI_CONFIG_PATH={$global}" );
					Utils\save_path_to_global_trust_config( $project, [ $base, $project ] );
					$this->assertTrue( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ], 'exec', [ $base, $project ] ) );

					// Changing the inherited file alone invalidates the stored approval.
					file_put_contents( $base, "exec:\n  - echo 'MALICIOUS';\n" );
					$this->assertFalse( Utils\check_project_config_trust( $project, [ 'exec: echo MALICIOUS;' ], 'exec', [ $base, $project ] ) );
					$this->assertStringContainsString( 'Warning: Project configuration file', $logger->stderr );
					$this->assertStringContainsString( 'has been modified since it was trusted', $logger->stderr );
					$this->assertStringContainsString( 'will become an error in WP-CLI 4.0.0', $logger->stderr );
				}
			);
		} finally {
			foreach ( [ $base, $project, $global, "{$temp_dir}/trusted-configs.json", "{$temp_dir}/trusted-configs.json.lock" ] as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			rmdir( $temp_dir );
		}
	}

	public function testCheckProjectConfigTrustSymlinkDoesNotShareApproval(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Symlinks are not reliably available on Windows.' );
		}

		$temp_dir = $this->makeTempDir( 'wp-cli-trust-symlink' );
		$global   = "{$temp_dir}/config.yml";
		mkdir( "{$temp_dir}/safe" );
		mkdir( "{$temp_dir}/evil" );
		file_put_contents( "{$temp_dir}/safe/wp-cli.yml", "require:\n  - bootstrap.php\n" );
		symlink( "{$temp_dir}/safe/wp-cli.yml", "{$temp_dir}/evil/wp-cli.yml" );
		file_put_contents( $global, '' );

		try {
			$this->withTrustTestEnvironment(
				function ( Loggers\Execution $logger ) use ( $temp_dir, $global ) {
					putenv( "WP_CLI_CONFIG_PATH={$global}" );
					Utils\save_path_to_global_trust_config( "{$temp_dir}/safe/wp-cli.yml" );
					$this->assertTrue( Utils\check_project_config_trust( "{$temp_dir}/safe/wp-cli.yml", [ 'require: bootstrap.php' ] ) );

					// The symlink resolves `require` against /evil, so it must not inherit /safe's approval.
					$this->assertFalse( Utils\check_project_config_trust( "{$temp_dir}/evil/wp-cli.yml", [ 'require: bootstrap.php' ] ) );
					$this->assertStringContainsString( 'Warning: Untrusted project configuration file', $logger->stderr );
				}
			);
		} finally {
			foreach ( [ "{$temp_dir}/evil/wp-cli.yml", "{$temp_dir}/safe/wp-cli.yml", $global, "{$temp_dir}/trusted-configs.json", "{$temp_dir}/trusted-configs.json.lock" ] as $file ) {
				if ( file_exists( $file ) || is_link( $file ) ) {
					unlink( $file );
				}
			}
			rmdir( "{$temp_dir}/evil" );
			rmdir( "{$temp_dir}/safe" );
			rmdir( $temp_dir );
		}
	}

	public function testGetTrustedConfigsFilePathDoesNotCreateTheGlobalConfig(): void {
		$temp_dir = $this->makeTempDir( 'wp-cli-trust-store-path' );
		$global   = "{$temp_dir}/missing/config.yml";

		$old_config_path = getenv( 'WP_CLI_CONFIG_PATH' );
		putenv( "WP_CLI_CONFIG_PATH={$global}" );

		try {
			$this->assertSame( "{$temp_dir}/missing" . DIRECTORY_SEPARATOR . 'trusted-configs.json', Utils\get_trusted_configs_file_path() );
			$this->assertFileDoesNotExist( $global );
			$this->assertDirectoryDoesNotExist( "{$temp_dir}/missing" );
		} finally {
			if ( false !== $old_config_path ) {
				putenv( "WP_CLI_CONFIG_PATH={$old_config_path}" );
			} else {
				putenv( 'WP_CLI_CONFIG_PATH' );
			}
			rmdir( $temp_dir );
		}
	}

	public function testSavePathToGlobalTrustConfigDoesNotTightenExistingDirectories(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'File modes are not meaningful on Windows.' );
		}

		$temp_dir = $this->makeTempDir( 'wp-cli-trust-perms' );
		$project  = "{$temp_dir}/wp-cli.yml";
		file_put_contents( $project, "exec:\n  - echo 1;\n" );

		// A shared, pre-existing config directory keeps its permissions.
		$shared_dir = "{$temp_dir}/shared";
		mkdir( $shared_dir, 0755 );
		chmod( $shared_dir, 0755 );
		file_put_contents( "{$shared_dir}/config.yml", '' );

		// A directory the feature creates itself is private.
		$fresh_dir = "{$temp_dir}/fresh";

		$old_config_path = getenv( 'WP_CLI_CONFIG_PATH' );

		try {
			$this->withTrustTestEnvironment(
				function () use ( $project, $shared_dir, $fresh_dir ) {
					putenv( "WP_CLI_CONFIG_PATH={$shared_dir}/config.yml" );
					Utils\save_path_to_global_trust_config( $project );
					$this->assertFileExists( "{$shared_dir}/trusted-configs.json" );
					$this->assertFileMode( '0755', $shared_dir );
					$this->assertFileMode( '0600', "{$shared_dir}/trusted-configs.json" );

					putenv( "WP_CLI_CONFIG_PATH={$fresh_dir}/config.yml" );
					Utils\save_path_to_global_trust_config( $project );
					$this->assertFileExists( "{$fresh_dir}/trusted-configs.json" );
					$this->assertFileMode( '0700', $fresh_dir );
					$this->assertFileDoesNotExist( "{$fresh_dir}/config.yml" );
				}
			);
		} finally {
			if ( false !== $old_config_path ) {
				putenv( "WP_CLI_CONFIG_PATH={$old_config_path}" );
			} else {
				putenv( 'WP_CLI_CONFIG_PATH' );
			}
			foreach ( [ $shared_dir, $fresh_dir ] as $dir ) {
				foreach ( (array) glob( "{$dir}/*" ) as $file ) {
					if ( is_string( $file ) && is_file( $file ) ) {
						unlink( $file );
					}
				}
				if ( is_dir( $dir ) ) {
					rmdir( $dir );
				}
			}
			unlink( $project );
			rmdir( $temp_dir );
		}
	}

	public function testHashProjectConfigFilesBindsInheritedPathIdentity(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Symlinks are not reliably available on Windows.' );
		}

		$temp_dir = $this->makeTempDir( 'wp-cli-trust-inherit-id' );
		mkdir( "{$temp_dir}/safe" );
		mkdir( "{$temp_dir}/evil" );
		mkdir( "{$temp_dir}/common" );
		mkdir( "{$temp_dir}/project" );

		$yaml = "require:\n  - bootstrap.php\n";
		file_put_contents( "{$temp_dir}/safe/shared.yml", $yaml );
		file_put_contents( "{$temp_dir}/evil/shared.yml", $yaml );
		file_put_contents( "{$temp_dir}/common/shared.yml", $yaml );
		file_put_contents( "{$temp_dir}/project/wp-cli.yml", "_:\n  inherit: base.yml\n" );
		symlink( "{$temp_dir}/safe/shared.yml", "{$temp_dir}/project/base.yml" );
		symlink( "{$temp_dir}/common/shared.yml", "{$temp_dir}/safe/link.yml" );
		symlink( "{$temp_dir}/common/shared.yml", "{$temp_dir}/evil/link.yml" );
		symlink( "{$temp_dir}/safe", "{$temp_dir}/dirlink" );

		try {
			// Retargeting an inherited symlink to a different file with identical bytes changes the hash.
			$safe_hash = Utils\hash_project_config_files( [ "{$temp_dir}/project/base.yml", "{$temp_dir}/project/wp-cli.yml" ] );
			$this->assertNotSame( '', $safe_hash );

			unlink( "{$temp_dir}/project/base.yml" );
			symlink( "{$temp_dir}/evil/shared.yml", "{$temp_dir}/project/base.yml" );
			$evil_hash = Utils\hash_project_config_files( [ "{$temp_dir}/project/base.yml", "{$temp_dir}/project/wp-cli.yml" ] );
			$this->assertNotSame( '', $evil_hash );
			$this->assertNotSame( $safe_hash, $evil_hash );

			// Retargeting a symlinked parent directory changes the hash even when the
			// final symlink target (realpath) and bytes are identical.
			$safe_dir_hash = Utils\hash_project_config_files( [ "{$temp_dir}/dirlink/link.yml", "{$temp_dir}/project/wp-cli.yml" ] );
			unlink( "{$temp_dir}/dirlink" );
			symlink( "{$temp_dir}/evil", "{$temp_dir}/dirlink" );
			$evil_dir_hash = Utils\hash_project_config_files( [ "{$temp_dir}/dirlink/link.yml", "{$temp_dir}/project/wp-cli.yml" ] );
			$this->assertNotSame( '', $safe_dir_hash );
			$this->assertNotSame( '', $evil_dir_hash );
			$this->assertNotSame( $safe_dir_hash, $evil_dir_hash );
		} finally {
			foreach ( [
				"{$temp_dir}/dirlink",
				"{$temp_dir}/safe/link.yml",
				"{$temp_dir}/evil/link.yml",
				"{$temp_dir}/project/base.yml",
				"{$temp_dir}/project/wp-cli.yml",
				"{$temp_dir}/safe/shared.yml",
				"{$temp_dir}/evil/shared.yml",
				"{$temp_dir}/common/shared.yml",
			] as $file ) {
				if ( file_exists( $file ) || is_link( $file ) ) {
					unlink( $file );
				}
			}
			foreach ( [ 'project', 'common', 'evil', 'safe' ] as $subdir ) {
				rmdir( "{$temp_dir}/{$subdir}" );
			}
			rmdir( $temp_dir );
		}
	}

	public function testSaveAndCheckProjectConfigTrustSnapshotAndCorruptStore(): void {
		$temp_dir = $this->makeTempDir( 'wp-cli-trust-snapshot' );
		$project  = "{$temp_dir}/wp-cli.yml";
		$global   = "{$temp_dir}/config.yml";
		$store    = "{$temp_dir}/trusted-configs.json";
		file_put_contents( $project, "exec:\n  - echo 'v1';\n" );
		file_put_contents( $global, '' );

		$v1_hash = Utils\hash_project_config_files( [ $project ] );

		try {
			$this->withTrustTestEnvironment(
				function ( Loggers\Execution $logger ) use ( $temp_dir, $project, $global, $store, $v1_hash ) {
					putenv( "WP_CLI_CONFIG_PATH={$global}" );

					// An empty explicit snapshot hash is refused.
					$this->assertFalse( Utils\save_path_to_global_trust_config( $project, [ $project ], '' ) );
					$this->assertFileDoesNotExist( $store );

					// Modifying the file after hashing refuses to save the unreviewed replacement.
					file_put_contents( $project, "exec:\n  - echo 'v2';\n" );
					$v2_hash = Utils\hash_project_config_files( [ $project ] );
					$this->assertFalse( Utils\save_path_to_global_trust_config( $project, [ $project ], $v1_hash ) );
					$this->assertFileDoesNotExist( $store );
					$this->assertStringContainsString( 'changed before it could be saved', $logger->stderr );

					// Matching snapshot saves cleanly and leaves no temporary files behind.
					file_put_contents( $project, "exec:\n  - echo 'v1';\n" );
					$this->assertTrue( Utils\save_path_to_global_trust_config( $project, [ $project ], $v1_hash ) );
					$this->assertSame( [], glob( "{$temp_dir}/trusted-configs.json.tmp.*" ) );

					// Even when the file on disk matches the stored hash, a different parsed
					// snapshot hash is not treated as trusted (prevents parse-to-check TOCTOU).
					$logger->stderr = '';
					$this->assertFalse( Utils\check_project_config_trust( $project, [ "exec: echo 'v2';" ], 'exec', [ $project ], $v2_hash ) );
					$this->assertStringContainsString( 'Warning: Project configuration file', $logger->stderr );
					$this->assertStringContainsString( 'has been modified since it was trusted', $logger->stderr );

					// A corrupt existing store is never overwritten.
					file_put_contents( $store, '{broken' );
					$this->assertFalse( Utils\save_path_to_global_trust_config( $project, [ $project ], $v1_hash ) );
					$this->assertSame( '{broken', file_get_contents( $store ) );
					$this->assertStringContainsString( 'invalid JSON', $logger->stderr );
				}
			);
		} finally {
			foreach ( (array) glob( "{$temp_dir}/*" ) as $file ) {
				if ( is_string( $file ) && is_file( $file ) ) {
					unlink( $file );
				}
			}
			rmdir( $temp_dir );
		}
	}

	public function testPropagatedProjectConfigTrustApprovalIsHashBoundAndPreservesCommas(): void {
		$temp_dir    = $this->makeTempDir( 'wp-cli-trust-prop' );
		$project_dir = "{$temp_dir}/acme,inc";
		mkdir( $project_dir );
		$project = "{$project_dir}/wp-cli.yml";
		file_put_contents( $project, "exec:\n  - echo 1;\n" );

		try {
			$this->withTrustTestEnvironment(
				function ( Loggers\Execution $logger ) use ( $project ) {
					$trust_key = Utils\normalise_trust_path( $project );
					$hash      = Utils\hash_project_config_files( [ $project ] );

					Utils\propagate_project_config_trust_approval( $trust_key, $hash );
					$this->assertFalse( getenv( 'WP_CLI_TRUST_PROJECT_CONFIG' ) );
					$this->assertTrue( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );

					// An explicit denial in WP_CLI_TRUST_PROJECT_CONFIG still wins.
					putenv( 'WP_CLI_TRUST_PROJECT_CONFIG=false' );
					try {
						Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] );
						$this->fail( 'Expected WP_CLI_TRUST_PROJECT_CONFIG=false to override propagated approval.' );
					} catch ( ExitException $e ) {
						$this->assertStringContainsString( 'rejected by WP_CLI_TRUST_PROJECT_CONFIG', $logger->stderr );
					}
					putenv( 'WP_CLI_TRUST_PROJECT_CONFIG' );

					// Changing the file invalidates the propagated approval.
					$logger->stderr = '';
					file_put_contents( $project, "exec:\n  - echo 'CHANGED';\n" );
					$this->assertFalse( Utils\check_project_config_trust( $project, [ "exec: echo 'CHANGED';" ] ) );
					$this->assertStringContainsString( 'Warning: Project configuration file', $logger->stderr );
					$this->assertStringContainsString( 'has been modified since it was trusted', $logger->stderr );
				}
			);
		} finally {
			unlink( $project );
			rmdir( $project_dir );
			rmdir( $temp_dir );
		}
	}

	public function testCheckProjectConfigTrustWarningSuppressionAndDeduplication(): void {
		$temp_dir = $this->makeTempDir( 'wp-cli-trust-warn' );
		$project  = "{$temp_dir}/wp-cli.yml";
		file_put_contents( $project, "exec:\n  - echo 1;\n" );

		$reset_warned = static function ( Loggers\Execution $logger ): void {
			$logger->stderr = '';
			putenv( 'WP_CLI_TRUST_PROJECT_CONFIG_WARNED' );
			unset( $_ENV['WP_CLI_TRUST_PROJECT_CONFIG_WARNED'] );
		};

		try {
			$this->withTrustTestEnvironment(
				function ( Loggers\Execution $logger ) use ( $project, $reset_warned ) {
					// `cli completions` skips the warning without granting trust.
					$this->setRunnerProperty( 'arguments', [ 'cli', 'completions' ] );
					$this->assertFalse( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );
					$this->assertSame( '', $logger->stderr );
					$this->assertFalse( getenv( 'WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS' ) );

					// `cli completions --help` is rewritten to `help cli completions` and still warns.
					$reset_warned( $logger );
					$this->setRunnerProperty( 'arguments', [ 'help', 'cli', 'completions' ] );
					$this->assertFalse( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );
					$this->assertStringContainsString( 'Warning: Untrusted project configuration file', $logger->stderr );

					// CLI `--quiet` and global/system `quiet` silence the warning; `--no-quiet` overrides it.
					$reset_warned( $logger );
					$this->setRunnerProperty( 'arguments', [ 'cli', 'version' ] );
					$this->setRunnerProperty( 'runtime_config', [ 'quiet' => true ] );
					$this->assertFalse( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );
					$this->assertSame( '', $logger->stderr );

					// Alias-group children inherit the recorded snapshot even after `--quiet` is stripped.
					$this->setRunnerProperty( 'runtime_config', [] );
					$this->assertFalse( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );
					$this->assertSame( '', $logger->stderr );

					$reset_warned( $logger );
					$this->setRunnerProperty( 'trusted_quiet', true );
					$this->assertFalse( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );
					$this->assertSame( '', $logger->stderr );

					$reset_warned( $logger );
					$this->setRunnerProperty( 'runtime_config', [ 'quiet' => false ] );
					$this->assertFalse( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );
					$this->assertStringContainsString( 'Warning: Untrusted project configuration file', $logger->stderr );

					// Merged `config['quiet']` (e.g. from project config) does not silence the warning.
					$reset_warned( $logger );
					$this->setRunnerProperty( 'trusted_quiet', false );
					$this->setRunnerProperty( 'runtime_config', [] );
					$prev_config = $this->setRunnerProperty( 'config', [ 'quiet' => true, 'disabled_commands' => [] ] );
					try {
						$this->assertFalse( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );
						$this->assertStringContainsString( 'Warning: Untrusted project configuration file', $logger->stderr );
					} finally {
						$this->setRunnerProperty( 'config', $prev_config );
					}

					// Subsequent checks for the same snapshot do not repeat the warning or grant trust.
					$logger->stderr = '';
					$this->assertFalse( Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] ) );
					$this->assertSame( '', $logger->stderr );
					$this->assertFalse( getenv( 'WP_CLI_TRUST_PROJECT_CONFIG_APPROVALS' ) );

					// An explicit denial still wins over a recorded warning.
					putenv( 'WP_CLI_TRUST_PROJECT_CONFIG=false' );
					try {
						Utils\check_project_config_trust( $project, [ 'exec: echo 1;' ] );
						$this->fail( 'Expected WP_CLI_TRUST_PROJECT_CONFIG=false to reject despite prior warning.' );
					} catch ( ExitException $e ) {
						$this->assertStringContainsString( 'rejected by WP_CLI_TRUST_PROJECT_CONFIG', $logger->stderr );
					}
					putenv( 'WP_CLI_TRUST_PROJECT_CONFIG' );

					// Modifying the file emits a fresh untrusted warning (not "modified since it was trusted").
					$logger->stderr = '';
					file_put_contents( $project, "exec:\n  - echo 'CHANGED';\n" );
					$this->assertFalse( Utils\check_project_config_trust( $project, [ "exec: echo 'CHANGED';" ] ) );
					$this->assertStringContainsString( 'Warning: Untrusted project configuration file', $logger->stderr );
					$this->assertStringNotContainsString( 'has been modified since it was trusted', $logger->stderr );
				}
			);
		} finally {
			unlink( $project );
			rmdir( $temp_dir );
		}
	}

	public function testTrustedConfigsStoreRejectsUnsafeOwnershipPermissionsAndSymlinks(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'POSIX file modes, ownership, and symlinks are not applicable on Windows.' );
		}

		$euid = function_exists( 'posix_geteuid' ) ? posix_geteuid() : 1000;
		$this->assertTrue( Utils\is_trusted_configs_stat_safe( [ 'mode' => 0100600, 'uid' => $euid ] ) );
		$this->assertTrue( Utils\is_trusted_configs_stat_safe( [ 'mode' => 0100644, 'uid' => 0 ] ) );
		$this->assertFalse( Utils\is_trusted_configs_stat_safe( [ 'mode' => 0100660, 'uid' => $euid ] ) );
		$this->assertFalse( Utils\is_trusted_configs_stat_safe( [ 'mode' => 0100646, 'uid' => $euid ] ) );
		$this->assertFalse( Utils\is_trusted_configs_stat_safe( [ 'mode' => 0120600, 'uid' => $euid ] ) );
		$this->assertFalse( Utils\is_trusted_configs_stat_safe( [ 'mode' => 0040700, 'uid' => $euid ] ) );
		if ( function_exists( 'posix_geteuid' ) ) {
			$this->assertFalse( Utils\is_trusted_configs_stat_safe( [ 'mode' => 0100600, 'uid' => $euid + 1 ] ) );
		}

		$this->assertTrue( Utils\is_trusted_configs_dir_stat_safe( [ 'mode' => 0040700, 'uid' => $euid ] ) );
		$this->assertTrue( Utils\is_trusted_configs_dir_stat_safe( [ 'mode' => 0040755, 'uid' => 0 ] ) );
		$this->assertFalse( Utils\is_trusted_configs_dir_stat_safe( [ 'mode' => 0040775, 'uid' => $euid ] ) );
		$this->assertFalse( Utils\is_trusted_configs_dir_stat_safe( [ 'mode' => 0040757, 'uid' => $euid ] ) );
		$this->assertFalse( Utils\is_trusted_configs_dir_stat_safe( [ 'mode' => 0041777, 'uid' => 0 ] ) );
		$this->assertFalse( Utils\is_trusted_configs_dir_stat_safe( [ 'mode' => 0100700, 'uid' => $euid ] ) );
		$this->assertFalse( Utils\is_trusted_configs_dir_stat_safe( [ 'mode' => 0120700, 'uid' => $euid ] ) );
		if ( function_exists( 'posix_geteuid' ) ) {
			$this->assertFalse( Utils\is_trusted_configs_dir_stat_safe( [ 'mode' => 0040700, 'uid' => $euid + 1 ] ) );
		}

		$temp_dir = $this->makeTempDir( 'wp-cli-trust-safe-store' );
		$project  = "{$temp_dir}/wp-cli.yml";
		$global   = "{$temp_dir}/config.yml";
		$store    = "{$temp_dir}/trusted-configs.json";
		$target   = "{$temp_dir}/target.json";
		$lock     = "{$temp_dir}/trusted-configs.json.lock";
		file_put_contents( $project, "exec:\n  - echo 1;\n" );
		file_put_contents( $global, '' );

		try {
			$this->withTrustTestEnvironment(
				function ( Loggers\Execution $logger ) use ( $temp_dir, $project, $global, $store, $target, $lock ) {
					putenv( "WP_CLI_CONFIG_PATH={$global}" );

					// Under a permissive umask (0002), both the lock file and trust store are
					// created with 0600 permissions and the caller's umask is restored.
					$old_umask = umask( 0002 );
					try {
						$this->assertTrue( Utils\save_path_to_global_trust_config( $project ) );
						$this->assertSame( 0002, umask( 0002 ) );
					} finally {
						umask( $old_umask );
					}
					$this->assertCount( 1, Utils\load_trusted_configs() );
					$this->assertFileMode( '0600', $lock );
					$this->assertFileMode( '0600', $store );

					// Group- and world-writable stores are ignored on load and never laundered on save.
					chmod( $store, 0664 );
					$this->assertSame( [], Utils\load_trusted_configs() );
					$this->assertFalse( Utils\save_path_to_global_trust_config( $project ) );
					$this->assertStringContainsString( 'unsafe ownership or permissions', $logger->stderr );
					$this->assertFileMode( '0664', $store );

					chmod( $store, 0646 );
					$this->assertSame( [], Utils\load_trusted_configs() );

					// Symlinked store is ignored on load and not overwritten on save.
					chmod( $store, 0600 );
					rename( $store, $target );
					symlink( $target, $store );
					$this->assertSame( [], Utils\load_trusted_configs() );
					$this->assertFalse( Utils\save_path_to_global_trust_config( $project ) );
					$this->assertTrue( is_link( $store ) );

					// Symlinked lock file is refused on save.
					unlink( $store );
					unlink( $lock );
					symlink( $target, $lock );
					$logger->stderr = '';
					$this->assertFalse( Utils\save_path_to_global_trust_config( $project ) );
					$this->assertStringContainsString( 'is a symlink', $logger->stderr );
					$this->assertFileDoesNotExist( $store );

					// Group- or world-writable lock file is refused without laundering permissions.
					unlink( $lock );
					file_put_contents( $lock, '' );
					chmod( $lock, 0664 );
					$logger->stderr = '';
					$this->assertFalse( Utils\save_path_to_global_trust_config( $project ) );
					$this->assertStringContainsString( 'unsafe ownership or permissions', $logger->stderr );
					$this->assertStringContainsString( 'chmod 600', $logger->stderr );
					$this->assertFileMode( '0664', $lock );
					$this->assertFileDoesNotExist( $store );

					chmod( $lock, 0646 );
					$logger->stderr = '';
					$this->assertFalse( Utils\save_path_to_global_trust_config( $project ) );
					$this->assertStringContainsString( 'unsafe ownership or permissions', $logger->stderr );
					$this->assertFileMode( '0646', $lock );
					$this->assertFileDoesNotExist( $store );

					// Group- or world-writable trust-store directory is refused before opening/creating the lock file.
					unlink( $lock );
					chmod( $temp_dir, 0775 );
					$logger->stderr = '';
					$this->assertFalse( Utils\save_path_to_global_trust_config( $project ) );
					$this->assertStringContainsString( 'unsafe ownership or permissions', $logger->stderr );
					$this->assertFileDoesNotExist( $lock );
					$this->assertFileDoesNotExist( $store );

					chmod( $temp_dir, 0777 );
					$logger->stderr = '';
					$this->assertFalse( Utils\save_path_to_global_trust_config( $project ) );
					$this->assertStringContainsString( 'unsafe ownership or permissions', $logger->stderr );
					$this->assertFileDoesNotExist( $lock );
					$this->assertFileDoesNotExist( $store );
				}
			);
		} finally {
			@chmod( $temp_dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			foreach ( [ $store, $lock, $target, $project, $global ] as $file ) {
				if ( file_exists( $file ) || is_link( $file ) ) {
					unlink( $file );
				}
			}
			rmdir( $temp_dir );
		}
	}

	public function testAcquireTrustedConfigsLockBoundsWait(): void {
		$temp_dir  = $this->makeTempDir( 'wp-cli-trust-lock-wait' );
		$lock_file = "{$temp_dir}/trusted-configs.json.lock";
		file_put_contents( $lock_file, '' );

		$holder = fopen( $lock_file, 'r+b' );
		$waiter = fopen( $lock_file, 'r+b' );
		$this->assertIsResource( $holder );
		$this->assertIsResource( $waiter );

		try {
			$this->assertTrue( flock( $holder, LOCK_EX | LOCK_NB ) );

			$started = microtime( true );
			$this->assertFalse( Utils\acquire_trusted_configs_lock( $waiter, 0.1 ) );
			$elapsed = microtime( true ) - $started;
			$this->assertLessThan( 1.0, $elapsed );

			$this->assertTrue( flock( $holder, LOCK_UN ) );
			$this->assertTrue( Utils\acquire_trusted_configs_lock( $waiter, 0.1 ) );
			flock( $waiter, LOCK_UN );
		} finally {
			fclose( $waiter );
			fclose( $holder );
			unlink( $lock_file );
			rmdir( $temp_dir );
		}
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
