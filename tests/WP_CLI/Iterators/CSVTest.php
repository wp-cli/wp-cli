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

	public function test_it_skips_a_byte_order_mark(): void {
		$filename = $this->create_csv_file(
			array(
				array( 'user login', 'user_email' ),
				array( 'bob', 'bob@example.com' ),
				array( 'ann', 'ann@example.com' ),
			)
		);
		file_put_contents( $filename, "\xEF\xBB\xBF" . file_get_contents( $filename ) );

		$expected = array(
			array(
				'user login' => 'bob',
				'user_email' => 'bob@example.com',
			),
			array(
				'user login' => 'ann',
				'user_email' => 'ann@example.com',
			),
		);

		$csv = new CSV( $filename );
		$this->assertSame( $expected, iterator_to_array( $csv ) );
		$this->assertSame( $expected, iterator_to_array( $csv ), 'The byte order mark should be skipped again after a rewind.' );
	}

	public function test_it_keeps_a_byte_order_mark_inside_a_quoted_column(): void {
		$filename = $this->create_csv_file( array() );
		file_put_contents( $filename, "\"\xEF\xBB\xBFfoo\",bar\nbaz,qux\n" );

		$this->assertSame(
			array(
				array(
					"\xEF\xBB\xBFfoo" => 'baz',
					'bar'             => 'qux',
				),
			),
			iterator_to_array( new CSV( $filename ) )
		);
	}

	public function test_it_skips_a_byte_order_mark_in_a_pipe(): void {
		if ( 'Windows' === PHP_OS_FAMILY || ! function_exists( 'posix_mkfifo' ) ) {
			$this->markTestSkipped( 'Named pipes are not available.' );
		}

		$filename = $this->create_csv_file(
			array(
				array( 'last, first', 'bar' ),
				array( 'baz', 'qux' ),
			)
		);
		file_put_contents( $filename, "\xEF\xBB\xBF" . file_get_contents( $filename ) );

		$fifo = $filename . '.fifo';
		$this->assertTrue( posix_mkfifo( $fifo, 0600 ) );
		exec( sprintf( '(cat %s > %s) > /dev/null 2>&1 &', escapeshellarg( $filename ), escapeshellarg( $fifo ) ) );

		try {
			$csv = new CSV( $fifo );
		} finally {
			unlink( $fifo );
		}

		$expected = array(
			array(
				'last, first' => 'baz',
				'bar'         => 'qux',
			),
		);

		$this->assertSame( $expected, iterator_to_array( $csv ) );
		$this->assertSame( $expected, iterator_to_array( $csv ), 'A pipe should be readable again after a rewind.' );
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
