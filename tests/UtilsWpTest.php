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
