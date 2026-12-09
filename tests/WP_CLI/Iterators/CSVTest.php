<?php

namespace WP_CLI\Tests\CSV;

use WP_CLI\Tests\TestCase;
use WP_CLI\Iterators\CSV;

class CSVTest extends TestCase {

	public function test_it_can_iterate_over_a_csv_file(): void {
		$filename = $this->create_csv_file(
			array(
				array( 'foo', 'bar' ),
				array( 'baz', 'qux' ),
			)
		);

		$expected = array(
			0 => array(
				'foo' => 'baz',
				'bar' => 'qux',
			),
		);

		foreach ( new CSV( $filename ) as $index => $row ) {
			$this->assertEquals( $expected[ $index ], $row );
		}
	}

	public function test_it_can_iterate_over_a_csv_file_with_custom_delimiter(): void {
		$filename = $this->create_csv_file(
			array(
				array( 'foo|bar' ),
				array( 'baz|qux' ),
			),
			'|'
		);

		$expected = array(
			0 => array(
				'foo|bar' => 'baz|qux',
			),
		);

		foreach ( new CSV( $filename, '|' ) as $index => $row ) {
			$this->assertEquals( $expected[ $index ], $row );
		}
	}

	public function test_it_can_iterate_over_a_csv_file_with_multiple_lines_in_a_value(): void {
		$filename = $this->create_csv_file(
			array(
				array( 'foo', "bar\nbaz" ),
				array( 'qux', "quux\nquuz" ),
			)
		);

		$expected = array(
			0 => array(
				'foo'      => 'qux',
				"bar\nbaz" => "quux\nquuz",
			),
		);

		foreach ( new CSV( $filename ) as $index => $row ) {
			$this->assertEquals( $expected[ $index ], $row );
		}
	}

	public function test_it_can_iterate_over_a_csv_file_with_multiple_lines_and_comma_in_a_value(): void {
		$filename = $this->create_csv_file(
			array(
				array( 'foo', "bar\nbaz,qux" ),
				array( 'quux', "quuz\ncorge,grault" ),
			)
		);

		$expected = array(
			0 => array(
				'foo'          => 'quux',
				"bar\nbaz,qux" => "quuz\ncorge,grault",
			),
		);

		foreach ( new CSV( $filename ) as $index => $row ) {
			$this->assertEquals( $expected[ $index ], $row );
		}
	}

	public function test_it_can_iterate_over_rows_longer_than_4096_bytes(): void {
		$long_value = str_repeat( 'a', 6000 );
		$filename   = $this->create_csv_file(
			array(
				array( 'id', 'content', 'tail' ),
				array( '1', $long_value, 'end-1' ),
				array( '2', 'short', 'end-2' ),
			)
		);

		$rows = iterator_to_array( new CSV( $filename ) );

		$this->assertCount( 2, $rows );
		$this->assertSame(
			array(
				'id'      => '1',
				'content' => $long_value,
				'tail'    => 'end-1',
			),
			$rows[0]
		);
		$this->assertSame(
			array(
				'id'      => '2',
				'content' => 'short',
				'tail'    => 'end-2',
			),
			$rows[1]
		);
	}

	/**
	 * @param array<int, array<int, string>> $data
	 * @param string                         $delimiter
	 * @return string
	 */
	private function create_csv_file( $data, $delimiter = ',' ) {
		$filename = tempnam( sys_get_temp_dir(), 'wp-cli-tests-' );

		/**
		 * @var resource $fp
		 */
		$fp = fopen( $filename, 'wb' );

		foreach ( $data as $row ) {
			fputcsv( $fp, $row, $delimiter, '"', '\\' );
		}

		fclose( $fp );

		register_shutdown_function(
			function () use ( $filename ) {
				unlink( $filename );
			}
		);

		return $filename;
	}
}
