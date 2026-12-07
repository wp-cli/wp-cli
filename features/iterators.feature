Feature: WP-CLI Iterators

  Scenario: CSV iterator reads rows exceeding 4096 bytes without splitting
    Given an empty directory
    And a check-csv.php file:
      """
      <?php
      $csv_path = getcwd() . '/wide.csv';
      $long_val = str_repeat( 'x', 6000 );
      $fp = fopen( $csv_path, 'wb' );
      fputcsv( $fp, [ 'id', 'body', 'tail' ], ',', '"', '\\' );
      fputcsv( $fp, [ '1', $long_val, 'done' ], ',', '"', '\\' );
      fclose( $fp );

      $rows = iterator_to_array( new WP_CLI\Iterators\CSV( $csv_path ) );
      WP_CLI::line( count( $rows ) . '|' . strlen( $rows[0]['body'] ) . '|' . $rows[0]['tail'] );
      """

    When I run `wp eval-file check-csv.php --skip-wordpress`
    Then STDOUT should be:
      """
      1|6000|done
      """
    And STDERR should be empty

  Scenario: Table iterator supports array wildcard fields and string or empty IN conditions
    Given a WP install
    And a check-table.php file:
      """
      <?php
      global $wpdb;
      $all = iterator_to_array(
          new WP_CLI\Iterators\Table(
              [
                  'table'  => $wpdb->posts,
                  'fields' => [ '*' ],
                  'where'  => [ 'post_status' => [ 'publish', 'draft' ] ],
              ]
          )
      );
      $empty = iterator_to_array(
          new WP_CLI\Iterators\Table(
              [
                  'table' => $wpdb->posts,
                  'where' => [ 'ID' => [] ],
              ]
          )
      );
      WP_CLI::line( ( count( $all ) >= 1 ? 'HAS_POSTS' : 'NO_POSTS' ) . '|' . count( $empty ) );
      """

    When I run `wp eval-file check-table.php`
    Then STDOUT should be:
      """
      HAS_POSTS|0
      """
    And STDERR should be empty

  Scenario: Query iterator paginates shrinking result sets and handles SQL clauses accurately
    Given a WP install
    And a check-query.php file:
      """
      <?php
      global $wpdb;
      $created = [];
      for ( $i = 1; $i <= 5; $i++ ) {
          $created[] = wp_insert_post(
              [
                  'post_title'  => "Shrink Post {$i}",
                  'post_status' => 'draft',
                  'post_type'   => 'post',
              ]
          );
      }

      // Lowercase/multiline SELECT with ORDER BY and shrinking result set (posts transition draft -> publish).
      $iterator = new WP_CLI\Iterators\Query(
          "select ID\nfrom {$wpdb->posts} where post_status = 'draft' and post_title like 'Shrink Post %' order by ID asc",
          2
      );
      $visited = [];
      foreach ( $iterator as $row ) {
          $visited[] = (int) $row->ID;
          $wpdb->update( $wpdb->posts, [ 'post_status' => 'publish' ], [ 'ID' => (int) $row->ID ] );
      }

      // Verify --1 subtraction before GROUP BY is treated as arithmetic, not a SQL comment.
      $grouped = iterator_to_array(
          new WP_CLI\Iterators\Query(
              "SELECT post_status, COUNT(*) AS total FROM {$wpdb->posts} WHERE ID > 0--1 GROUP BY post_status",
              2
          )
      );

      sort( $created );
      sort( $visited );
      WP_CLI::line( ( $created === $visited ? 'ALL_VISITED' : 'MISSED' ) . '|' . ( count( $grouped ) >= 1 ? 'GROUPED_OK' : 'GROUPED_FAIL' ) );
      """

    When I run `wp eval-file check-query.php`
    Then STDOUT should be:
      """
      ALL_VISITED|GROUPED_OK
      """
    And STDERR should be empty

