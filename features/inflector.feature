Feature: Inflector

  Scenario: Inflector::reset() restores default rules and compound irregular words inflect properly
    Given an empty directory
    And a check-inflector.php file:
      """
      <?php
      WP_CLI\Inflector::rules( 'plural', [ 'irregular' => [ 'widget' => 'widgetry' ] ] );
      $custom = WP_CLI\Inflector::pluralize( 'widget' );
      WP_CLI\Inflector::reset();
      $restored = WP_CLI\Inflector::pluralize( 'widget' );
      $plural   = WP_CLI\Inflector::pluralize( 'red-leaf' );
      $singular = WP_CLI\Inflector::singularize( 'good-people' );
      WP_CLI::line( "{$custom}|{$restored}|{$plural}|{$singular}" );
      """

    When I run `wp eval-file check-inflector.php --skip-wordpress`
    Then STDOUT should be:
      """
      widgetry|widgets|red-leaves|good-person
      """
    And STDERR should be empty
