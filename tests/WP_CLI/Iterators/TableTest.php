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
			'array wildcard'           => [ [ '*' ], '*' ],
		];
	}

	public function test_build_where_conditions_array_values(): void {
		global $wpdb;
		$prev_wpdb = $wpdb;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test stub for $wpdb.
		$wpdb = new class() {
			/**
			 * Minimal wpdb::prepare() stub for unit testing.
			 *
			 * @param string                          $query
			 * @param array<int, int|string>|int|string ...$args
			 * @return string
			 */
			public function prepare( $query, ...$args ): string {
				/** @var array<int, int|string> $values */
				$values = ( 1 === count( $args ) && is_array( $args[0] ) ) ? $args[0] : $args;
				$i      = 0;
				return (string) preg_replace_callback(
					'/%([ds])/',
					static function ( $m ) use ( $values, &$i ) {
						$val = $values[ $i++ ];
						if ( 'd' === $m[1] ) {
							return (string) (int) $val;
						}
						return "'" . str_replace( "'", "\\'", (string) $val ) . "'";
					},
					$query
				);
			}
		};

		try {
			$method = new ReflectionMethod( Table::class, 'build_where_conditions' );
			if ( PHP_VERSION_ID < 80100 ) {
				// @phpstan-ignore method.deprecated
				$method->setAccessible( true );
			}

			$this->assertSame(
				"post_status IN ('publish', 'draft')",
				$method->invoke( null, [ 'post_status' => [ 'publish', 'draft' ] ] )
			);

			$this->assertSame(
				'ID IN (1, 2, 3)',
				$method->invoke( null, [ 'ID' => [ 1, 2, 3 ] ] )
			);

			$this->assertSame(
				'1 = 0',
				$method->invoke( null, [ 'ID' => [] ] )
			);

			$this->assertSame(
				"post_title IN ('O\\'Brien')",
				$method->invoke( null, [ 'post_title' => [ "O'Brien" ] ] )
			);

			$this->assertSame(
				'1 = 0 AND (post_status = "publish" OR post_status = "draft")',
				$method->invoke(
					null,
					[
						'ID' => [],
						'post_status = "publish" OR post_status = "draft"',
					]
				)
			);
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring $wpdb after test.
			$wpdb = $prev_wpdb;
		}
	}
}
