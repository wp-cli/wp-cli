Feature: wp-config

  Scenario: Default WordPress install with WP_CONFIG_PATH specified in environment variable
    Given a WP installation
    And a wp-config-override.php file:
      """
      <?php
      define( 'DB_NAME', '{DB_NAME}' );
      define( 'DB_USER', '{DB_USER}' );
      define( 'DB_PASSWORD', '{DB_PASSWORD}' );
      define( 'DB_HOST', '{DB_HOST}' );
      define( 'DB_CHARSET', 'utf8' );
      define( 'DB_COLLATE', '' );
      $table_prefix = 'wp_';

      // Provide custom define in override only that we can test against
      define( 'TEST_CONFIG_OVERRIDE', 'success' );

      if ( ! defined( 'ABSPATH' ) ) {
          define( 'ABSPATH', __DIR__ . '/' );
      }
      require_once ABSPATH . 'wp-settings.php';
      """

    When I try `WP_CLI_ERROR_RERUN=no wp eval "echo 'TEST_CONFIG_OVERRIDE => ' . TEST_CONFIG_OVERRIDE;"`
    Then STDOUT should not contain:
      """
      TEST_CONFIG_OVERRIDE => success
      """

    When I run `WP_CONFIG_PATH=wp-config-override.php wp eval "echo 'TEST_CONFIG_OVERRIDE => ' . TEST_CONFIG_OVERRIDE;"`
    Then STDERR should be empty
    And STDOUT should contain:
      """
      TEST_CONFIG_OVERRIDE => success
      """

  @skip-windows
  Scenario: Path::replace_path_consts() safely escapes resolved symlinks containing single quotes
    Given an empty directory
    And a check-path.php file:
      """
      <?php
      $real_dir = getcwd() . "/user's dir";
      mkdir( $real_dir, 0755, true );
      $real_file = $real_dir . '/config.php';
      file_put_contents( $real_file, "<?php\n" );
      $link_dir = getcwd() . '/link';
      symlink( $real_dir, $link_dir );

      $code     = WP_CLI\Path::replace_path_consts( 'return __FILE__ . "|" . __DIR__;', $link_dir . '/config.php' );
      $result   = eval( $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Intentional: testing generated PHP code from Path::replace_path_consts().
      $expected = realpath( $real_file ) . '|' . dirname( realpath( $real_file ) );
      if ( $result !== $expected ) {
          WP_CLI::error( "Mismatch: {$result} !== {$expected}" );
      }
      WP_CLI::line( 'OK' );
      """

    When I run `wp eval-file check-path.php --skip-wordpress`
    Then STDOUT should be:
      """
      OK
      """
    And STDERR should be empty

