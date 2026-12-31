<?php

use PHPUnit\Framework\Attributes\DataProvider;
use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;

class UtilsWpTest extends TestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once WP_CLI_ROOT . '/php/utils-wp.php';
	}

	/**
	 * Entries of the skip lists are trimmed, so a space after a comma does not matter.
	 *
	 * @dataProvider dataProviderSkipLists
	 *
	 * @param string|array<int, string> $skip_list
	 */
	#[DataProvider( 'dataProviderSkipLists' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testSkipListsAreTrimmed( $skip_list, bool $expected ): void {
		$runner   = WP_CLI::get_runner();
		$property = new \ReflectionProperty( $runner, 'config' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$property->setAccessible( true );
		}
		$original = (array) $property->getValue( $runner );

		try {
			$property->setValue(
				$runner,
				array_merge(
					$original,
					[
						'skip-plugins' => $skip_list,
						'skip-themes'  => $skip_list,
					]
				)
			);

			if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
				define( 'WP_PLUGIN_DIR', '/wp/wp-content/plugins' );
			}
			if ( ! defined( 'WP_CONTENT_DIR' ) ) {
				define( 'WP_CONTENT_DIR', '/wp/wp-content' );
			}

			$this->assertSame( $expected, Utils\is_plugin_skipped( WP_PLUGIN_DIR . '/hello/hello.php' ), 'plugin' );
			$this->assertSame( $expected, Utils\is_theme_skipped( WP_CONTENT_DIR . '/themes/hello' ), 'theme' );
		} finally {
			$property->setValue( $runner, $original );
		}
	}

	/**
	 * @return array<string, array{string|array<int, string>, bool}>
	 */
	public static function dataProviderSkipLists(): array {
		return [
			'no space'          => [ 'akismet,hello', true ],
			'space after comma' => [ 'akismet, hello', true ],
			'spaces both sides' => [ ' akismet , hello ', true ],
			'empty entry'       => [ 'akismet, ,hello', true ],
			'single entry'      => [ ' hello', true ],
			'array list'        => [ [ 'akismet', 'hello' ], true ],
			'not in the list'   => [ 'akismet, other', false ],
			'partial name'      => [ 'akismet, hell', false ],
		];
	}

	/**
	 * @dataProvider dataProviderWpCleanErrorMessage
	 */
	#[DataProvider( 'dataProviderWpCleanErrorMessage' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testWpCleanErrorMessage( string $input, string $expected ): void {
		$this->assertSame( $expected, Utils\wp_clean_error_message( $input ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function dataProviderWpCleanErrorMessage(): array {
		return [
			'h1 and p'      => [
				'<h1>Error establishing a database connection</h1><p>Check <code>wp-config.php</code>.</p><p>Extra details</p>',
				'Error establishing a database connection. Check `wp-config.php`.',
			],
			'h1 only'       => [
				'<h1>Database Error</h1>',
				'Database Error.',
			],
			'p only'        => [
				'<p>There has been a critical error on this website.</p>',
				'There has been a critical error on this website.',
			],
			'prefix with p' => [
				'Notice: <p>Something went wrong.</p>',
				'Notice: Something went wrong.',
			],
			'plain text'    => [
				'Plain error &amp; message',
				'Plain error & message',
			],
		];
	}
}
