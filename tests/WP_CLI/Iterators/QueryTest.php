<?php

namespace WP_CLI\Tests\Iterators;

use ReflectionProperty;
use WP_CLI\Iterators\Query;
use WP_CLI\Tests\TestCase;

class QueryTest extends TestCase {

	/**
	 * @var mixed
	 */
	private $prev_wpdb;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->prev_wpdb = $wpdb;
	}

	public function tear_down(): void {
		global $wpdb;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring $wpdb after test.
		$wpdb = $this->prev_wpdb;
		parent::tear_down();
	}

	private function get_count_query( Query $iterator ): string {
		$prop = new ReflectionProperty( Query::class, 'count_query' );
		if ( PHP_VERSION_ID < 80100 ) {
			// @phpstan-ignore method.deprecated
			$prop->setAccessible( true );
		}

		/** @var string $value */
		$value = $prop->getValue( $iterator );
		return $value;
	}

	public function test_count_query_handles_case_multiline_order_by_and_group_by(): void {
		global $wpdb;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test stub for $wpdb.
		$wpdb = new \stdClass();

		$lowercase = new Query( "select ID\nfrom wp_posts where post_status = 'publish' order by ID desc" );
		$this->assertSame( "SELECT COUNT(*) FROM wp_posts where post_status = 'publish'", $this->get_count_query( $lowercase ) );

		$grouped = new Query( 'SELECT post_author, COUNT(*) FROM wp_posts GROUP BY post_author' );
		$this->assertSame( '', $this->get_count_query( $grouped ) );

		$quoted_from = new Query( "SELECT 'x from y' AS label, ID FROM wp_posts WHERE post_status = 'publish'" );
		$this->assertSame( "SELECT COUNT(*) FROM wp_posts WHERE post_status = 'publish'", $this->get_count_query( $quoted_from ) );

		$quoted_group_by = new Query( "SELECT ID FROM wp_posts WHERE post_title = 'GROUP BY'" );
		$this->assertSame( "SELECT COUNT(*) FROM wp_posts WHERE post_title = 'GROUP BY'", $this->get_count_query( $quoted_group_by ) );

		$quoted_order_by = new Query( "SELECT ID FROM wp_posts WHERE post_title = 'a ORDER BY b'" );
		$this->assertSame( "SELECT COUNT(*) FROM wp_posts WHERE post_title = 'a ORDER BY b'", $this->get_count_query( $quoted_order_by ) );

		$subquery_from = new Query( 'SELECT (SELECT 1 FROM wp_options LIMIT 1) AS x, ID FROM wp_posts ORDER BY ID ASC' );
		$this->assertSame( 'SELECT COUNT(*) FROM wp_posts', $this->get_count_query( $subquery_from ) );

		$double_minus_group = new Query( 'SELECT post_author FROM wp_posts WHERE ID > 0--1 GROUP BY post_author' );
		$this->assertSame( '', $this->get_count_query( $double_minus_group ) );

		$user_var_from = new Query( 'SELECT @from AS marker, ID FROM wp_posts ORDER BY ID' );
		$this->assertSame( 'SELECT COUNT(*) FROM wp_posts', $this->get_count_query( $user_var_from ) );

		$dollar_alias = new Query( "SELECT ID AS marker\$from FROM wp_posts WHERE post_status = 'publish'" );
		$this->assertSame( "SELECT COUNT(*) FROM wp_posts WHERE post_status = 'publish'", $this->get_count_query( $dollar_alias ) );

		$non_ascii_alias = new Query( "SELECT ID AS caféfrom FROM wp_posts WHERE post_status = 'publish'" );
		$this->assertSame( "SELECT COUNT(*) FROM wp_posts WHERE post_status = 'publish'", $this->get_count_query( $non_ascii_alias ) );

		$qualified_col = new Query( 'SELECT r.from FROM records AS r WHERE active = 1 ORDER BY r.id' );
		$this->assertSame( 'SELECT COUNT(*) FROM records AS r WHERE active = 1', $this->get_count_query( $qualified_col ) );

		$spaced_qualified_col = new Query( 'SELECT r . from FROM records AS r WHERE active = 1 ORDER BY r.id' );
		$this->assertSame( 'SELECT COUNT(*) FROM records AS r WHERE active = 1', $this->get_count_query( $spaced_qualified_col ) );

		$trailing_decimal_from = new Query( "SELECT ID, 1. FROM wp_posts WHERE post_status = 'publish'" );
		$this->assertSame( "SELECT COUNT(*) FROM wp_posts WHERE post_status = 'publish'", $this->get_count_query( $trailing_decimal_from ) );

		$trailing_decimal_group = new Query( 'SELECT post_author, 1. FROM wp_posts WHERE ID > 1. GROUP BY post_author' );
		$this->assertSame( '', $this->get_count_query( $trailing_decimal_group ) );

		$trailing_decimal_order = new Query( 'SELECT ID FROM wp_posts WHERE ID > 1. ORDER BY ID' );
		$this->assertSame( 'SELECT COUNT(*) FROM wp_posts WHERE ID > 1.', $this->get_count_query( $trailing_decimal_order ) );

		$leading_decimal_from = new Query( "SELECT .5, ID FROM wp_posts WHERE post_status = 'publish'" );
		$this->assertSame( "SELECT COUNT(*) FROM wp_posts WHERE post_status = 'publish'", $this->get_count_query( $leading_decimal_from ) );
	}

	public function test_shrinking_result_set_never_produces_negative_offset_and_rewind_resets_row_count(): void {
		global $wpdb;

		$stub = new class() {
			/** @var string */
			public $last_error = '';

			/** @var array<int, int> */
			public $counts = [ 10, 1, 1 ];

			/** @var array<int, string> */
			public $queries = [];

			/** @var int */
			private $count_calls = 0;

			/**
			 * @param string $query
			 * @return int
			 */
			public function get_var( $query ): int {
				$idx = $this->count_calls++;
				return $this->counts[ $idx ] ?? 0;
			}

			/**
			 * @param string $query
			 * @return array<int, object>
			 */
			public function get_results( $query ): array {
				$this->queries[] = $query;
				if ( 1 === count( $this->queries ) ) {
					return [ (object) [ 'ID' => 1 ], (object) [ 'ID' => 2 ] ];
				}
				return [];
			}
		};

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test stub for $wpdb.
		$wpdb     = $stub;
		$iterator = new Query( 'SELECT ID FROM wp_posts', 2 );

		$items = iterator_to_array( $iterator );
		$this->assertCount( 2, $items );

		// Second chunk had count drop from 10 to 1 while offset was 2; offset must clamp to 0 (not -7).
		$this->assertSame( 'SELECT ID FROM wp_posts LIMIT 2 OFFSET 0', $stub->queries[0] );
		$this->assertSame( 'SELECT ID FROM wp_posts LIMIT 2 OFFSET 0', $stub->queries[1] );

		// Rewind after count dropped further must also start with OFFSET 0 (not negative).
		$stub->counts[] = 0;
		$iterator->rewind();
		$this->assertFalse( $iterator->valid() );
		$this->assertSame( 'SELECT ID FROM wp_posts LIMIT 2 OFFSET 0', $stub->queries[2] );
	}
}
