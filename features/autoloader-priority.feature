Feature: Framework autoloader takes priority over package autoloaders

  Scenario: Verify framework autoloader is prepended
    Given an empty directory
    And a test-command.php file:
      """
      <?php
      /**
       * Test command to check autoloader order
       *
       * @when before_wp_load
       */
      class Test_Autoloader_Command extends WP_CLI_Command {
          public function check() {
              $autoloaders = spl_autoload_functions();
              $count       = count( $autoloaders );
              WP_CLI::log( "Total autoloaders registered: {$count}" );

              $first_wpcli_position = null;

              foreach ( $autoloaders as $index => $loader ) {
                  if ( is_array( $loader ) && isset( $loader[0] ) ) {
                      $class  = is_object( $loader[0] ) ? get_class( $loader[0] ) : $loader[0];
                      $method = isset( $loader[1] ) ? $loader[1] : '';
                      WP_CLI::log( "Autoloader {$index}: {$class}::{$method}" );

                      // Track first WP_CLI autoloader position
                      if ( $first_wpcli_position === null && $class === 'WP_CLI\\Autoloader' ) {
                          $first_wpcli_position = $index;
                      }
                  }
              }

              if ( $first_wpcli_position === null ) {
                  WP_CLI::error( 'WP_CLI\\Autoloader not found in registered autoloaders' );
              }

              // Verify the WP_CLI autoloader is in an early position (0, 1, or 2).
              // It's expected to be at or near the start of the autoloader queue to ensure it has priority.
              if ( $first_wpcli_position <= 2 ) {
                  WP_CLI::success( "WP_CLI\\Autoloader is at position {$first_wpcli_position} (early in the queue)" );
              } else {
                  WP_CLI::error( "WP_CLI\\Autoloader is at position {$first_wpcli_position}, should be in first 3 positions!" );
              }
          }
      }
      WP_CLI::add_command( 'test-autoloader', 'Test_Autoloader_Command' );
      """

    When I run `wp --require=test-command.php test-autoloader check`
    Then STDOUT should contain:
      """
      early in the queue
      """
    And STDOUT should contain:
      """
      Success:
      """

  Scenario: Old framework class should not break cmd-dump
    Given a WP installation
    And a wp-content/old-dispatcher/WP_CLI/Dispatcher/RootCommand.php file:
      """
      <?php
      namespace WP_CLI\Dispatcher;

      // Old version without get_hook() - this should NOT be loaded
      class RootCommand {
          public function __construct() {
              throw new \Exception( 'OLD RootCommand loaded - autoloader priority failed!' );
          }
      }
      """
    And a composer.json file:
      """
      {
        "autoload": {
          "psr-4": {
            "WP_CLI\\": "wp-content/old-dispatcher/WP_CLI/"
          }
        }
      }
      """
    And I run `composer dump-autoload 2>&1`

    When I run `wp cli cmd-dump`
    Then STDOUT should contain:
      """
      "name":"wp"
      """
    And STDERR should not contain:
      """
      OLD RootCommand loaded
      """

  Scenario: Stale framework classes in packages directory do not shadow WP-CLI framework classes
    Given an empty directory
    And a packages/vendor/old-framework/WP_CLI/Fetchers/Site.php file:
      """
      <?php
      namespace WP_CLI\Fetchers;

      class Site {
          const FROM_STALE_PACKAGE = true;
      }
      """
    And a packages/vendor/autoload.php file:
      """
      <?php
      if ( ! class_exists( 'Composer\Autoload\ClassLoader', false ) ) {
          require WP_CLI_VENDOR_DIR . '/composer/ClassLoader.php';
      }

      $loader = new Composer\Autoload\ClassLoader();
      $loader->addClassMap(
          [
              'WP_CLI\Fetchers\Site' => __DIR__ . '/old-framework/WP_CLI/Fetchers/Site.php',
          ]
      );
      $loader->register( true );

      return $loader;
      """
    And a check-framework.php file:
      """
      <?php
      /**
       * Verify framework class is not shadowed by installed packages.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'check-framework-autoloader',
          static function () {
              if ( defined( 'WP_CLI\Fetchers\Site::FROM_STALE_PACKAGE' ) ) {
                  WP_CLI::error( 'Stale framework class loaded from packages directory.' );
              }

              WP_CLI::success( 'Framework class loaded from WP-CLI.' );
          }
      );
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: ./packages
      """

    When I run `wp --require=check-framework.php check-framework-autoloader`
    Then STDOUT should contain:
      """
      Success: Framework class loaded from WP-CLI.
      """
    And STDERR should be empty

  Scenario: Stale bundled helper classes in packages directory do not shadow bundled helpers
    Given an empty directory
    And a packages/vendor/old-extension-command/src/WP_CLI/Fetchers/Plugin.php file:
      """
      <?php
      namespace WP_CLI\Fetchers;

      class Plugin extends Base {
          const FROM_STALE_PACKAGE = true;
      }
      """
    And a packages/vendor/autoload.php file:
      """
      <?php
      if ( ! class_exists( 'Composer\Autoload\ClassLoader', false ) ) {
          require WP_CLI_VENDOR_DIR . '/composer/ClassLoader.php';
      }

      $loader = new Composer\Autoload\ClassLoader();
      $loader->addClassMap(
          [
              'WP_CLI\Fetchers\Plugin' => __DIR__ . '/old-extension-command/src/WP_CLI/Fetchers/Plugin.php',
          ]
      );
      $loader->register( true );

      return $loader;
      """
    And a check-helper.php file:
      """
      <?php
      /**
       * Verify runtime helper class is not shadowed by stale packages.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'check-bundled-helper',
          static function () {
              if ( defined( 'WP_CLI\Fetchers\Plugin::FROM_STALE_PACKAGE' ) ) {
                  WP_CLI::error( 'Stale helper class loaded from packages directory.' );
              }

              WP_CLI::success( 'Bundled helper class loaded.' );
          }
      );
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: ./packages
      """

    When I run `wp --require=check-helper.php check-bundled-helper`
    Then STDOUT should contain:
      """
      Success: Bundled helper class loaded.
      """
    And STDERR should be empty

  Scenario: Stale CommandWithUpgrade in packages directory does not break plugin and theme commands
    Given a WP installation
    And a packages/vendor/old-extension-command/src/WP_CLI/CommandWithUpgrade.php file:
      """
      <?php
      namespace WP_CLI;

      // Simulates an outdated 2.x copy missing discard_update_data_stored_while_skipping().
      abstract class CommandWithUpgrade extends \WP_CLI_Command {}
      """
    And a packages/vendor/autoload.php file:
      """
      <?php
      if ( ! class_exists( 'Composer\Autoload\ClassLoader', false ) ) {
          require WP_CLI_VENDOR_DIR . '/composer/ClassLoader.php';
      }

      $loader = new Composer\Autoload\ClassLoader();
      $loader->addClassMap(
          [
              'WP_CLI\CommandWithUpgrade' => __DIR__ . '/old-extension-command/src/WP_CLI/CommandWithUpgrade.php',
          ]
      );
      $loader->register( true );

      return $loader;
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: ./packages
      """

    When I run `wp plugin list`
    Then the return code should be 0

    When I run `wp theme list`
    Then the return code should be 0

  Scenario: Stale CommandWithDBObject in packages directory does not break entity list commands
    Given a WP installation
    And a packages/vendor/old-entity-command/src/WP_CLI/CommandWithDBObject.php file:
      """
      <?php
      namespace WP_CLI;

      // Simulates an outdated copy of CommandWithDBObject from an older entity-command package.
      abstract class CommandWithDBObject extends \WP_CLI_Command {}
      """
    And a packages/vendor/autoload.php file:
      """
      <?php
      if ( ! class_exists( 'Composer\Autoload\ClassLoader', false ) ) {
          require WP_CLI_VENDOR_DIR . '/composer/ClassLoader.php';
      }

      $loader = new Composer\Autoload\ClassLoader();
      $loader->addClassMap(
          [
              'WP_CLI\CommandWithDBObject' => __DIR__ . '/old-entity-command/src/WP_CLI/CommandWithDBObject.php',
          ]
      );
      $loader->register( true );

      return $loader;
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: ./packages
      """

    When I run `wp post list`
    Then the return code should be 0

    When I run `wp user list`
    Then the return code should be 0

    When I run `wp comment list`
    Then the return code should be 0
