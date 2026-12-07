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
