<?php

use WP_CLI\Inflector;
use WP_CLI\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class InflectorTest extends TestCase {

	/**
	 * @dataProvider dataProviderPluralize
	 */
	#[DataProvider( 'dataProviderPluralize' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testPluralize( string $singular, string $expected ): void {
		$this->assertSame( $expected, Inflector::pluralize( $singular ) );
	}

	public static function dataProviderPluralize(): array {
		return [
			[ 'string', 'strings' ], // Regular.
			[ 'person', 'people' ],  // Irregular.
			[ 'Person', 'People' ],  // Capitalized irregular.
			[ 'red-leaf', 'red-leaves' ], // Compound irregular.
			[ 'red-Leaf', 'red-Leaves' ], // Capitalized compound irregular.
			[ 'good-person', 'good-people' ], // Compound irregular.
			[ 'scissors', 'scissors' ], // Uncountable.
		];
	}

	/**
	 * @dataProvider dataProviderSingularize
	 */
	#[DataProvider( 'dataProviderSingularize' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function testSingularize( string $singular, string $expected ): void {
		$this->assertSame( $expected, Inflector::singularize( $singular ) );
	}

	public static function dataProviderSingularize(): array {
		return [
			[ 'strings', 'string' ], // Regular.
			[ 'people', 'person' ],  // Irregular.
			[ 'People', 'Person' ],  // Capitalized irregular.
			[ 'red-leaves', 'red-leaf' ], // Compound irregular.
			[ 'red-Leaves', 'red-Leaf' ], // Capitalized compound irregular.
			[ 'good-people', 'good-person' ], // Compound irregular.
			[ 'scissors', 'scissors' ], // Uncountable.
		];
	}

	public function testResetRestoresInitialRules(): void {
		Inflector::rules(
			'plural',
			[
				'irregular' => [ 'widget' => 'widgetry' ],
			]
		);

		$this->assertSame( 'widgetry', Inflector::pluralize( 'widget' ) );

		// First call to reset() must immediately restore default rules and clear cache.
		Inflector::reset();

		$this->assertSame( 'widgets', Inflector::pluralize( 'widget' ) );
	}
}
