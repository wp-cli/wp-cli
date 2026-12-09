<?php

namespace WP_CLI\Iterators;

use Iterator;

/**
 * Iterates over results of a query, split into many queries via LIMIT and OFFSET
 *
 * @source https://gist.github.com/4060005
 *
 * @implements \Iterator<int, object>
 */
class Query implements Iterator {

	/**
	 * How many rows to retrieve at once.
	 *
	 * @var int
	 */
	private $chunk_size;

	/**
	 * The query as a string.
	 *
	 * @var string
	 */
	private $query = '';

	/**
	 * The count query as a string.
	 *
	 * @var string
	 */
	private $count_query = '';

	/**
	 * The global index in the iterator.
	 *
	 * @var int
	 */
	private $global_index = 0;

	/**
	 * The index in the current chunk of results.
	 *
	 * @var int
	 */
	private $index_in_results = 0;

	/**
	 * The current chunk of results.
	 *
	 * @var array<int, mixed>
	 */
	private $results = [];

	/**
	 * The total row count.
	 *
	 * @var int
	 */
	private $row_count = 0;

	/**
	 * The current offset for queries.
	 *
	 * @var int
	 */
	private $offset = 0;

	/**
	 * The database connection object.
	 *
	 * @var \wpdb
	 */
	private $db = null;

	/**
	 * Whether the iterator is depleted.
	 *
	 * @var bool
	 */
	private $depleted = false;

	/**
	 * Creates a new query iterator
	 *
	 * This will loop over all users, but will retrieve them 100 by 100:
	 * <code>
	 * foreach( new Iterators\Query( 'SELECT * FROM users', 100 ) as $user ) {
	 *     tickle( $user );
	 * }
	 * </code>
	 *
	 * @param string $query The query as a string. It shouldn't include any LIMIT clauses
	 * @param int $chunk_size How many rows to retrieve at once; default value is 500 (optional)
	 */
	public function __construct( $query, $chunk_size = 500 ) {
		/**
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$this->query = $query;

		$this->count_query = self::build_count_query( $query );

		$this->chunk_size = $chunk_size;

		$this->db = $wpdb;
	}

	/**
	 * Build a `SELECT COUNT(*)` query from a `SELECT` query by scanning top-level
	 * SQL clauses outside string literals, quoted identifiers, comments, and parentheses.
	 *
	 * Returns an empty string when no top-level `FROM` clause exists or when a
	 * top-level `GROUP BY` clause is present (where `COUNT(*)` returns per-group counts).
	 *
	 * @param string $query Original SQL query.
	 * @return string Count query, or empty string if count adjustment should be skipped.
	 */
	private static function build_count_query( $query ) {
		$len          = strlen( $query );
		$depth        = 0;
		$from_end     = null;
		$order_by_pos = null;
		$prev_keyword = null;
		$prev_pos     = 0;
		$after_dot    = false;
		$after_digits = false;
		$i            = 0;

		while ( $i < $len ) {
			$ch = $query[ $i ];

			// Single-quoted, double-quoted, or backtick-quoted literal/identifier.
			if ( "'" === $ch || '"' === $ch || '`' === $ch ) {
				$quote = $ch;
				++$i;
				while ( $i < $len ) {
					if ( '\\' === $query[ $i ] && '`' !== $quote ) {
						$i += 2;
						continue;
					}
					if ( $quote === $query[ $i ] ) {
						if ( $i + 1 < $len && $quote === $query[ $i + 1 ] ) {
							$i += 2;
							continue;
						}
						++$i;
						break;
					}
					++$i;
				}
				$prev_keyword = null;
				$after_dot    = false;
				$after_digits = false;
				continue;
			}

			// Line comment: `# ...` or MySQL `-- <whitespace/control|EOF> ...`.
			if (
				'#' === $ch
				|| (
					'-' === $ch
					&& $i + 1 < $len
					&& '-' === $query[ $i + 1 ]
					&& ( $i + 2 === $len || ord( $query[ $i + 2 ] ) <= 0x20 || 0x7F === ord( $query[ $i + 2 ] ) )
				)
			) {
				$after_digits = false;
				$nl           = strpos( $query, "\n", $i );
				if ( false === $nl ) {
					break;
				}
				$i = $nl + 1;
				continue;
			}

			// Block comment: `/* ... */`.
			if ( '/' === $ch && $i + 1 < $len && '*' === $query[ $i + 1 ] ) {
				$after_digits = false;
				$end          = strpos( $query, '*/', $i + 2 );
				if ( false === $end ) {
					break;
				}
				$i = $end + 2;
				continue;
			}

			if ( '(' === $ch ) {
				++$depth;
				$prev_keyword = null;
				$after_dot    = false;
				$after_digits = false;
				++$i;
				continue;
			}

			if ( ')' === $ch ) {
				$depth        = max( 0, $depth - 1 );
				$prev_keyword = null;
				$after_dot    = false;
				$after_digits = false;
				++$i;
				continue;
			}

			// User or system variable (`@from`, `@@global.var`): skip its name so it is not read as a keyword.
			if ( '@' === $ch ) {
				++$i;
				if ( $i < $len && '@' === $query[ $i ] ) {
					++$i;
				}
				while ( $i < $len ) {
					$c = $query[ $i ];
					if (
						( $c >= 'A' && $c <= 'Z' )
						|| ( $c >= 'a' && $c <= 'z' )
						|| ( $c >= '0' && $c <= '9' )
						|| '_' === $c
						|| '$' === $c
						|| '.' === $c
						|| ord( $c ) >= 0x80
					) {
						++$i;
					} else {
						break;
					}
				}
				$prev_keyword = null;
				$after_dot    = false;
				$after_digits = false;
				continue;
			}

			if (
				0 === $depth
				&& (
					( $ch >= 'A' && $ch <= 'Z' )
					|| ( $ch >= 'a' && $ch <= 'z' )
					|| ( $ch >= '0' && $ch <= '9' )
					|| '_' === $ch
					|| '$' === $ch
					|| ord( $ch ) >= 0x80
				)
			) {
				$start         = $i;
				$is_all_digits = ( $ch >= '0' && $ch <= '9' );
				++$i;
				while ( $i < $len ) {
					$c = $query[ $i ];
					if ( $c >= '0' && $c <= '9' ) {
						++$i;
					} elseif (
						( $c >= 'A' && $c <= 'Z' )
						|| ( $c >= 'a' && $c <= 'z' )
						|| '_' === $c
						|| '$' === $c
						|| ord( $c ) >= 0x80
					) {
						$is_all_digits = false;
						++$i;
					} else {
						break;
					}
				}

				if ( $after_dot ) {
					$after_dot    = false;
					$after_digits = false;
					$prev_keyword = null;
					continue;
				}

				$after_digits = $is_all_digits;

				$word = strtoupper( substr( $query, $start, $i - $start ) );
				if ( 'FROM' === $word && null === $from_end ) {
					$from_end     = $i;
					$prev_keyword = null;
				} elseif ( 'GROUP' === $word || 'ORDER' === $word ) {
					$prev_keyword = $word;
					$prev_pos     = $start;
				} elseif ( 'BY' === $word && null !== $prev_keyword ) {
					if ( 'GROUP' === $prev_keyword ) {
						return '';
					}
					$order_by_pos = $prev_pos;
					$prev_keyword = null;
				} else {
					$prev_keyword = null;
				}
				continue;
			}

			if ( ' ' !== $ch && "\t" !== $ch && "\n" !== $ch && "\r" !== $ch ) {
				$prev_keyword = null;
				$after_dot    = ( 0 === $depth && '.' === $ch && ! $after_digits );
			}
			$after_digits = false;

			++$i;
		}

		if ( null === $from_end ) {
			return '';
		}

		$tail = ( null !== $order_by_pos && $order_by_pos >= $from_end )
			? substr( $query, $from_end, $order_by_pos - $from_end )
			: substr( $query, $from_end );

		return 'SELECT COUNT(*) FROM ' . trim( $tail );
	}

	/**
	 * Reduces the offset when the query row count shrinks
	 *
	 * In cases where the iterated rows are being updated such that they will no
	 * longer be returned by the original query, the offset must be reduced to
	 * iterate over all remaining rows.
	 */
	private function adjust_offset_for_shrinking_result_set(): void {
		if ( empty( $this->count_query ) ) {
			return;
		}

		$row_count = (int) $this->db->get_var( $this->count_query );

		if ( $row_count < $this->row_count ) {
			$this->offset = max( 0, $this->offset - ( $this->row_count - $row_count ) );
		}

		$this->row_count = $row_count;
	}

	/**
	 * @return bool
	 */
	private function load_items_from_db() {
		$this->adjust_offset_for_shrinking_result_set();

		$query   = $this->query . sprintf( ' LIMIT %d OFFSET %d', $this->chunk_size, $this->offset );
		$results = $this->db->get_results( $query );

		if ( ! $results ) {
			if ( $this->db->last_error ) {
				throw new Exception( 'Database error: ' . $this->db->last_error );
			}

			return false;
		}

		$this->results = $results;

		$this->offset += $this->chunk_size;
		return true;
	}

	#[\ReturnTypeWillChange]
	public function current() {
		return (object) $this->results[ $this->index_in_results ];
	}

	#[\ReturnTypeWillChange]
	public function key() {
		return $this->global_index;
	}

	#[\ReturnTypeWillChange]
	public function next() {
		++$this->index_in_results;
		++$this->global_index;
	}

	#[\ReturnTypeWillChange]
	public function rewind() {
		$this->results          = [];
		$this->global_index     = 0;
		$this->index_in_results = 0;
		$this->row_count        = 0;
		$this->offset           = 0;
		$this->depleted         = false;
	}

	#[\ReturnTypeWillChange]
	public function valid() {
		if ( $this->depleted ) {
			return false;
		}

		if ( ! isset( $this->results[ $this->index_in_results ] ) ) {
			$items_loaded = $this->load_items_from_db();

			if ( ! $items_loaded ) {
				$this->rewind();
				$this->depleted = true;
				return false;
			}

			$this->index_in_results = 0;
		}

		return true;
	}
}
