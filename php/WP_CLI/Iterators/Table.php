<?php

namespace WP_CLI\Iterators;

/**
 * @source https://gist.github.com/4060005
 */
class Table extends Query {

	/**
	 * Creates an iterator over a database table.
	 *
	 * <code>
	 * foreach( new Iterators\Table( array( 'table' => $wpdb->posts, 'fields' => array( 'ID', 'post_content' ) ) ) as $post ) {
	 *     count_words_for( $post->ID, $post->post_content );
	 * }
	 * </code>
	 *
	 * <code>
	 * foreach( new Iterators\Table( array( 'table' => $wpdb->posts, 'where' => 'ID = 8 OR post_status = "publish"' ) ) as $post ) {
	 *     …
	 * }
	 * </code>
	 *
	 * <code>
	 * foreach( new PostIterator( array( 'table' => $wpdb->posts, 'where' => array( 'post_status' => 'publish', 'post_date_gmt BETWEEN x AND y' ) ) ) as $post ) {
	 *     …
	 * }
	 * </code>
	 *
	 * @param array<string, mixed> $args Supported arguments:
	 *      table – the name of the database table
	 *      fields – an array of columns to get from the table, '*' is a valid value and the default
	 *      where – conditions for filtering rows. Supports two formats:
	 *              = string – this will be the where clause
	 *              = array – each element is treated as a condition if it's positional, or as column => value if
	 *                it's a key/value pair. In the latter case the value is automatically quoted and escaped
	 *      append - add arbitrary extra SQL
	 */
	public function __construct( $args = [] ) {
		$defaults   = [
			'fields'     => '*',
			'where'      => [],
			'append'     => '',
			'table'      => null,
			'chunk_size' => 500,
		];
		$args       = array_merge( $defaults, $args );
		$table      = is_string( $args['table'] ) ? $args['table'] : '';
		$append     = is_string( $args['append'] ) ? $args['append'] : '';
		$chunk_size = is_numeric( $args['chunk_size'] ) ? (int) $args['chunk_size'] : 500;

		/** @var array<int, string>|string $fields_arg */
		$fields_arg = is_array( $args['fields'] ) || is_string( $args['fields'] ) ? $args['fields'] : '*';
		/** @var array<string, mixed>|string $where_arg */
		$where_arg = is_array( $args['where'] ) || is_string( $args['where'] ) ? $args['where'] : [];

		$fields     = self::build_fields( $fields_arg );
		$conditions = self::build_where_conditions( $where_arg );
		$where_sql  = $conditions ? " WHERE $conditions" : '';
		$query      = "SELECT $fields FROM `$table` $where_sql $append";

		parent::__construct( $query, $chunk_size );
	}

	/**
	 * @param array<int, string>|string $fields
	 * @return string
	 */
	private static function build_fields( $fields ) {
		if ( is_string( $fields ) ) {
			$fields = array_values(
				array_filter(
					array_map( 'trim', explode( ',', $fields ) ),
					static function ( $name ) {
						return '' !== $name;
					}
				)
			);
		}

		if ( [ '*' ] === $fields ) {
			return '*';
		}

		return implode(
			', ',
			array_map(
				function ( $v ) {
					return "`$v`";
				},
				$fields
			)
		);
	}

	/**
	 * @param array<string, mixed>|string $where
	 * @return string
	 */
	private static function build_where_conditions( $where ) {
		global $wpdb;
		if ( is_array( $where ) ) {
			$conditions = [];
			foreach ( $where as $key => $value ) {
				if ( is_array( $value ) ) {
					if ( empty( $value ) ) {
						$conditions[] = '1 = 0';
						continue;
					}

					$placeholders = [];
					$values       = [];
					foreach ( $value as $item ) {
						$placeholders[] = is_int( $item ) ? '%d' : '%s';
						$values[]       = $item;
					}

					/** @var string $prepared */
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic placeholder list built from array values.
					$prepared     = $wpdb->prepare( implode( ', ', $placeholders ), $values );
					$conditions[] = $key . ' IN (' . $prepared . ')';
				} elseif ( is_numeric( $key ) ) {
					/** @var string $value */
					$conditions[] = '(' . $value . ')';
				} else {
					$conditions[] = $key . $wpdb->prepare( ' = %s', $value );
				}
			}
			/** @var array<string> $conditions */
			$where = implode( ' AND ', $conditions );
		}
		return $where;
	}
}
