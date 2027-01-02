<?php

namespace WP_CLI\Iterators;

use Countable;
use Iterator;
use ReturnTypeWillChange;
use SplFileObject;
use WP_CLI;

/**
 * Allows incrementally reading and parsing lines from a CSV file.
 *
 * @implements \Iterator<int, string[]|false>
 */
class CSV implements Countable, Iterator {

	const ROW_SIZE = 4096;

	/**
	 * The escape character to pass to PHP's CSV functions for standard (RFC 4180) CSV.
	 *
	 * Turns off PHP's proprietary escaping, which leaves a quote after a backslash as is.
	 * PHP versions before 7.4 don't accept an empty string, so use a NUL byte there.
	 *
	 * @var string
	 */
	const ESCAPE_CHAR = PHP_VERSION_ID >= 70400 ? '' : "\0";

	/**
	 * The name of the CSV file.
	 *
	 * @var string
	 */
	private $filename;

	/**
	 * The file pointer resource.
	 *
	 * @var resource
	 */
	private $file_pointer;

	/**
	 * The CSV delimiter.
	 *
	 * @var string
	 */
	private $delimiter;

	/**
	 * The escape character the file is read with.
	 *
	 * @var string
	 */
	private $escape_char = self::ESCAPE_CHAR;

	/**
	 * The column names.
	 *
	 * @var array<int, string|null>
	 */
	private $columns;

	/**
	 * The current index in the iterator.
	 *
	 * @var int
	 */
	private $current_index;

	/**
	 * The current element (row) or false.
	 *
	 * @var string[]|false
	 */
	private $current_element;

	/**
	 * Instantiate a new CSV iterator.
	 *
	 * @param string $filename  The name of the CSV file.
	 * @param string $delimiter The CSV delimiter.
	 */
	public function __construct( $filename, $delimiter = ',' ) {
		$this->filename = $filename;
		$file_pointer   = fopen( $filename, 'rb' );

		if ( ! $file_pointer ) {
			WP_CLI::error( sprintf( 'Could not open file: %s', $filename ) );
		}

		$this->file_pointer = $file_pointer;
		$this->delimiter    = $delimiter;
	}

	#[ReturnTypeWillChange]
	public function rewind() {
		rewind( $this->file_pointer );

		// Earlier versions of WP-CLI wrote CSV with PHP's proprietary escaping, so keep reading it.
		$this->escape_char = $this->is_standard_csv() ? self::ESCAPE_CHAR : '\\';

		$this->columns = fgetcsv( $this->file_pointer, 0, $this->delimiter, '"', $this->escape_char ) ?: [];

		$this->current_index = -1;
		$this->next();
	}

	#[ReturnTypeWillChange]
	public function current() {
		return $this->current_element;
	}

	#[ReturnTypeWillChange]
	public function key() {
		return $this->current_index;
	}

	#[ReturnTypeWillChange]
	public function next() {
		$this->current_element = false;

		while ( true ) {
			$row = fgetcsv( $this->file_pointer, 0, $this->delimiter, '"', $this->escape_char );

			if ( false === $row ) {
				break;
			}

			$element = [];
			foreach ( $this->columns as $i => $key ) {
				if ( null !== $key && isset( $row[ $i ] ) ) {
					$element[ $key ] = $row[ $i ];
				}
			}

			if ( ! empty( $element ) ) {
				$this->current_element = $element;
				++$this->current_index;

				break;
			}
		}
	}

	/**
	 * Check whether all quotes in the rest of the file are used as described in RFC 4180.
	 *
	 * They must enclose a whole field, or be doubled inside of one. The position in the
	 * file doesn't change. Streams that can't be rewound are not checked.
	 *
	 * @return bool
	 */
	private function is_standard_csv() {
		if ( ! stream_get_meta_data( $this->file_pointer )['seekable'] ) {
			return false;
		}

		$start       = (int) ftell( $this->file_pointer );
		$boundaries  = [ $this->delimiter, "\r", "\n" ];
		$is_standard = true;
		$in_quotes   = false;

		while ( $is_standard ) {
			$line = fgets( $this->file_pointer );
			if ( false === $line ) {
				break;
			}

			$parts = explode( '"', $line );
			$last  = count( $parts ) - 1;
			foreach ( $parts as $i => $part ) {
				if ( $i > 0 ) {
					$in_quotes = ! $in_quotes;
				}

				// An empty part outside of quotes is a doubled quote, or the start or end of a line.
				if ( $in_quotes || '' === $part ) {
					continue;
				}

				if (
					( $i > 0 && ! in_array( $part[0], $boundaries, true ) )
					|| ( $i < $last && ! in_array( substr( $part, -1 ), $boundaries, true ) )
				) {
					$is_standard = false;
					break;
				}
			}
		}

		fseek( $this->file_pointer, $start );

		return $is_standard && ! $in_quotes;
	}

	/**
	 * @return int<0, max>
	 */
	#[ReturnTypeWillChange]
	public function count() {
		$file = new SplFileObject( $this->filename, 'r' );
		$file->seek( PHP_INT_MAX );
		return max( 0, $file->key() + 1 );
	}

	#[ReturnTypeWillChange]
	public function valid() {
		return is_array( $this->current_element );
	}
}
