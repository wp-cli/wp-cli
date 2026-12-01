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
    Then STDERR should be empty

    When I run `wp theme list`
    Then STDERR should be empty

    When I run `wp eval 'echo ( new ReflectionClass( "WP_CLI\\CommandWithUpgrade" ) )->getFileName();'`
    Then STDOUT should not contain:
      """
      old-extension-command
      """
    And STDERR should be empty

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
    Then STDERR should be empty

    When I run `wp user list`
    Then STDERR should be empty

    When I run `wp comment list`
    Then STDERR should be empty

    When I run `wp eval 'echo ( new ReflectionClass( "WP_CLI\\CommandWithDBObject" ) )->getFileName();'`
    Then STDOUT should not contain:
      """
      old-entity-command
      """
    And STDERR should be empty

  Scenario: Eager class loading inside package autoload_files does not load stale bundled classes
    Given an empty directory
    And a packages/vendor/old-extension-command/src/WP_CLI/CommandWithUpgrade.php file:
      """
      <?php
      namespace WP_CLI;

      abstract class CommandWithUpgrade extends \WP_CLI_Command {
          const FROM_STALE_PACKAGE = true;
      }
      """
    And a packages/vendor/community/eager-cmd/eager-cmd.php file:
      """
      <?php
      // Trigger eager autoloading of WP_CLI\CommandWithUpgrade right at package
      // bootstrap file scope (the exact window where Composer has prepended
      // the packages autoloader).
      abstract class Eager_Package_Upgrade_Base extends \WP_CLI\CommandWithUpgrade {}

      class Eager_Package_Upgrade_Command extends WP_CLI_Command {
          public function check() {
              if ( defined( 'WP_CLI\CommandWithUpgrade::FROM_STALE_PACKAGE' ) ) {
                  WP_CLI::error( 'Stale CommandWithUpgrade loaded during package autoload_files.' );
              }
              if ( ! method_exists( 'WP_CLI\CommandWithUpgrade', 'discard_update_data_stored_while_skipping' ) ) {
                  WP_CLI::error( 'Bundled CommandWithUpgrade methods missing.' );
              }
              WP_CLI::success( 'Bundled CommandWithUpgrade loaded.' );
          }
      }

      WP_CLI::add_command(
          'eager-pkg-upgrade',
          'Eager_Package_Upgrade_Command',
          [ 'when' => 'before_wp_load' ]
      );
      """
    And a packages/vendor/composer/autoload_files.php file:
      """
      <?php
      $vendorDir = dirname( __DIR__ );

      return [
          'wpcli_test_eager_pkg_cmd' => $vendorDir . '/community/eager-cmd/eager-cmd.php',
      ];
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

      $files = require __DIR__ . '/composer/autoload_files.php';
      foreach ( $files as $file_id => $file_path ) {
          if ( empty( $GLOBALS['__composer_autoload_files'][ $file_id ] ) ) {
              $GLOBALS['__composer_autoload_files'][ $file_id ] = true;
              require $file_path;
          }
      }

      return $loader;
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: ./packages
      """

    When I run `wp eager-pkg-upgrade check`
    Then STDOUT should contain:
      """
      Success: Bundled CommandWithUpgrade loaded.
      """
    And STDERR should be empty

  Scenario: Package command extending a bundled parent resolves the parent from WP-CLI instead of stale packages
    Given an empty directory
    And a packages/vendor/old-entity-command/src/WP_CLI/CommandWithDBObject.php file:
      """
      <?php
      namespace WP_CLI;

      abstract class CommandWithDBObject extends \WP_CLI_Command {
          const FROM_STALE_PACKAGE = true;
      }
      """
    And a packages/vendor/community/entity-ext/src/Community_Entity_Command.php file:
      """
      <?php
      class Community_Entity_Command extends \WP_CLI\CommandWithDBObject {
          /**
           * Checks where CommandWithDBObject was loaded from.
           *
           * @when before_wp_load
           */
          public function check() {
              if ( defined( 'WP_CLI\CommandWithDBObject::FROM_STALE_PACKAGE' ) ) {
                  WP_CLI::error( 'Stale CommandWithDBObject loaded via package command.' );
              }
              WP_CLI::success( 'Bundled CommandWithDBObject loaded.' );
          }
      }
      """
    And a packages/vendor/community/entity-ext/entity-ext.php file:
      """
      <?php
      WP_CLI::add_command( 'community-entity', 'Community_Entity_Command' );
      """
    And a packages/vendor/composer/autoload_files.php file:
      """
      <?php
      $vendorDir = dirname( __DIR__ );

      return [
          'wpcli_test_community_entity' => $vendorDir . '/community/entity-ext/entity-ext.php',
      ];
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
              'Community_Entity_Command'   => __DIR__ . '/community/entity-ext/src/Community_Entity_Command.php',
          ]
      );
      $loader->register( true );

      $files = require __DIR__ . '/composer/autoload_files.php';
      foreach ( $files as $file_id => $file_path ) {
          if ( empty( $GLOBALS['__composer_autoload_files'][ $file_id ] ) ) {
              $GLOBALS['__composer_autoload_files'][ $file_id ] = true;
              require $file_path;
          }
      }

      return $loader;
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: ./packages
      """

    When I run `wp community-entity check`
    Then STDOUT should contain:
      """
      Success: Bundled CommandWithDBObject loaded.
      """
    And STDERR should be empty

  Scenario: Self-unregistering autoloaders are not resurrected when loading packages
    Given an empty directory
    And a oneshot-autoloader.php file:
      """
      <?php
      function wpcli_test_oneshot_autoload( $class_name ) {
          if ( 'WP_CLI_Test_Trigger_Oneshot' === $class_name ) {
              spl_autoload_unregister( 'wpcli_test_oneshot_autoload' );
          }
      }

      spl_autoload_register( 'wpcli_test_oneshot_autoload', true, false );

      /**
       * Checks whether the one-shot autoloader stayed unregistered.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'check-oneshot-autoloader',
          static function () {
              $autoloaders = spl_autoload_functions() ?: [];
              if ( in_array( 'wpcli_test_oneshot_autoload', $autoloaders, true ) ) {
                  WP_CLI::error( 'One-shot autoloader was resurrected.' );
              }
              WP_CLI::success( 'One-shot autoloader remained unregistered.' );
          }
      );
      """
    And a packages/vendor/autoload.php file:
      """
      <?php
      class_exists( 'WP_CLI_Test_Trigger_Oneshot' );
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: ./packages
      """

    When I run `wp --require=oneshot-autoloader.php check-oneshot-autoloader`
    Then STDOUT should contain:
      """
      Success: One-shot autoloader remained unregistered.
      """
    And STDERR should be empty

  Scenario: Package autoload file throwing an exception warns and continues loading remaining packages
    Given an empty directory
    And a packages/vendor/community/broken/broken.php file:
      """
      <?php
      throw new RuntimeException( 'broken package init' );
      """
    And a packages/vendor/community/healthy/healthy.php file:
      """
      <?php
      WP_CLI::add_command(
          'healthy-pkg',
          static function () {
              WP_CLI::success( 'Healthy package ran.' );
          },
          [ 'when' => 'before_wp_load' ]
      );
      """
    And a packages/vendor/composer/autoload_files.php file:
      """
      <?php
      $vendorDir = dirname( __DIR__ );

      return [
          'wpcli_test_broken_pkg'  => $vendorDir . '/community/broken/broken.php',
          'wpcli_test_healthy_pkg' => $vendorDir . '/community/healthy/healthy.php',
      ];
      """
    And a packages/vendor/autoload.php file:
      """
      <?php
      $files = require __DIR__ . '/composer/autoload_files.php';
      foreach ( $files as $file_id => $file_path ) {
          if ( empty( $GLOBALS['__composer_autoload_files'][ $file_id ] ) ) {
              $GLOBALS['__composer_autoload_files'][ $file_id ] = true;
              require $file_path;
          }
      }
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: ./packages
      """

    When I try `wp healthy-pkg`
    Then the return code should be 0
    And STDOUT should contain:
      """
      Success: Healthy package ran.
      """
    And STDERR should contain:
      """
      Warning: Failed to load package autoload file
      """
    And STDERR should contain:
      """
      broken package init
      """
