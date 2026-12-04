<?php

namespace WP_CLI\Tests\Iterators;

use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use WP_CLI\Iterators\Table;
use WP_CLI\Tests\TestCase;

class TableTest extends TestCase {

	/**
	 * @dataProvider data_build_fields
	 *
	 * @param array<int, string>|string $fields
	 */
	#[DataProvider( 'data_build_fields' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_build_fields( $fields, string $expected ): void {
		$method = new ReflectionMethod( Table::class, 'build_fields' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$method->setAccessible( true );
		}

		$this->assertSame( $expected, $method->invoke( null, $fields ) );
	}

	/**
	 * @return array<string, array{array<int, string>|string, string}>
	 */
	public static function data_build_fields(): array {
		return [
			'wildcard'                 => [ '*', '*' ],
			'wildcard, trailing comma' => [ '*,', '*' ],
			'wildcard, trailing space' => [ '*, ', '*' ],
			'plain list'               => [ 'id,name', '`id`, `name`' ],
			'trailing comma'           => [ 'id,', '`id`' ],
			'doubled comma'            => [ 'id,,name', '`id`, `name`' ],
			'whitespace-only entry'    => [ 'a, ,b', '`a`, `b`' ],
			'column named zero'        => [ '0,id', '`0`, `id`' ],
			'array of fields'          => [ [ 'id', 'name' ], '`id`, `name`' ],
		];
	}
}
