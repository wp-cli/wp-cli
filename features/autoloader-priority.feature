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
                  if ( is_array( $loader ) ) {
                      $class  = is_object( $loader[0] ) ? get_class( $loader[0] ) : $loader[0];
                      $method = $loader[1];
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
      class RootCommand extends CompositeCommand {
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

          public function get( $arg ) {
              return false;
          }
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

    When I run `wp eval "echo ( new ReflectionClass( 'WP_CLI\CommandWithUpgrade' ) )->getFileName();"`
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

    When I run `wp eval "echo ( new ReflectionClass( 'WP_CLI\CommandWithDBObject' ) )->getFileName();"`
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
      $vendor_dir = dirname( __DIR__ );

      return [
          'wpcli_test_eager_pkg_cmd' => $vendor_dir . '/community/eager-cmd/eager-cmd.php',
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
      $vendor_dir = dirname( __DIR__ );

      return [
          'wpcli_test_community_entity' => $vendor_dir . '/community/entity-ext/entity-ext.php',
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
      $vendor_dir = dirname( __DIR__ );

      return [
          'wpcli_test_broken_pkg'  => $vendor_dir . '/community/broken/broken.php',
          'wpcli_test_healthy_pkg' => $vendor_dir . '/community/healthy/healthy.php',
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

  Scenario: Framework classes from an autoloader registered in wp-config.php do not shadow WP-CLI
    Given a WP installation
    And a stale/SynopsisValidator.php file:
      """
      <?php
      namespace WP_CLI;

      class SynopsisValidator {
          public function __construct() {}
      }
      """
    And a stale/Site.php file:
      """
      <?php
      namespace WP_CLI\Fetchers;

      class Site {
          const FROM_STALE_CONFIG = true;
      }
      """
    And a stale/Site_Config_Helper.php file:
      """
      <?php
      class Site_Config_Helper {
          public static function label() {
              return 'Loaded from wp-config.php.';
          }
      }
      """
    And a stale/autoload.php file:
      """
      <?php
      if ( ! class_exists( 'Composer\Autoload\ClassLoader', false ) ) {
          require WP_CLI_VENDOR_DIR . '/composer/ClassLoader.php';
      }

      $stale_loader = new Composer\Autoload\ClassLoader();
      $stale_loader->addClassMap(
          [
              'WP_CLI\SynopsisValidator' => __DIR__ . '/SynopsisValidator.php',
              'WP_CLI\Fetchers\Site'     => __DIR__ . '/Site.php',
              'Site_Config_Helper'       => __DIR__ . '/Site_Config_Helper.php',
          ]
      );
      $stale_loader->register( true );
      """
    And "<?php" replaced with "<?php require __DIR__ . '/stale/autoload.php';" in the wp-config.php file
    And a wp-content/mu-plugins/check-framework.php file:
      """
      <?php
      if ( defined( 'WP_CLI' ) && WP_CLI ) {
          if ( defined( 'WP_CLI\Fetchers\Site::FROM_STALE_CONFIG' ) ) {
              WP_CLI::error( 'Stale framework class loaded during WordPress bootstrap.' );
          }
      }
      """
    And an early-cmd.php file:
      """
      <?php
      WP_CLI::add_command(
          'early-config-cmd',
          static function () {
              WP_CLI::line( 'Early command ran.' );
          },
          [ 'when' => 'after_wp_config_load' ]
      );
      """

    When I run `wp option get home`
    Then STDOUT should be:
      """
      https://example.com
      """
    And STDERR should be empty

    When I run `wp --require=early-cmd.php early-config-cmd`
    Then STDOUT should be:
      """
      Early command ran.
      """
    And STDERR should be empty

    When I run `wp eval "echo Site_Config_Helper::label();"`
    Then STDOUT should be:
      """
      Loaded from wp-config.php.
      """
    And STDERR should be empty

  Scenario: Mustache classes from an autoloader registered in wp-config.php do not shadow WP-CLI
    Given a WP installation
    And a stale/Engine.php file:
      """
      <?php
      namespace Mustache;

      class Engine {
          public function __construct() {}

          public function render( $template, $context = [] ) {
              return 'Stale Mustache engine loaded from wp-config.php.';
          }
      }
      """
    And a stale/autoload.php file:
      """
      <?php
      if ( ! class_exists( 'Composer\Autoload\ClassLoader', false ) ) {
          require WP_CLI_VENDOR_DIR . '/composer/ClassLoader.php';
      }

      $stale_loader = new Composer\Autoload\ClassLoader();
      $stale_loader->addClassMap(
          [
              'Mustache\Engine' => __DIR__ . '/Engine.php',
          ]
      );
      $stale_loader->register( true );
      """
    And "<?php" replaced with "<?php require __DIR__ . '/stale/autoload.php';" in the wp-config.php file
    And a wp-content/mu-plugins/hello-command.php file:
      """
      <?php
      if ( defined( 'WP_CLI' ) && WP_CLI ) {
          /**
           * Says hello.
           *
           * ## OPTIONS
           *
           * <name>
           * : Who to greet.
           */
          WP_CLI::add_command(
              'hello',
              static function ( $args ) {
                  WP_CLI::line( "Hello {$args[0]}" );
              }
          );
      }
      """

    When I run `wp help hello`
    Then STDOUT should contain:
      """
      wp hello <name>
      """
    And STDOUT should not contain:
      """
      Stale Mustache engine
      """
    And STDERR should be empty

  Scenario: Legacy PSR-0 Mustache autoloader registered in wp-config.php does not cause class redeclaration
    Given a WP installation
    And a site-lib/Mustache/Engine.php file:
      """
      <?php
      class Mustache_Engine {}
      """
    And a site-lib/autoload.php file:
      """
      <?php
      if ( ! class_exists( 'Composer\Autoload\ClassLoader', false ) ) {
          require WP_CLI_VENDOR_DIR . '/composer/ClassLoader.php';
      }

      $loader = new Composer\Autoload\ClassLoader();
      $loader->add( 'Mustache', __DIR__ );
      $loader->register( true );
      """
    And "<?php" replaced with "<?php require __DIR__ . '/site-lib/autoload.php';" in the wp-config.php file
    And a wp-content/mu-plugins/hello-command.php file:
      """
      <?php
      $mustache = new Mustache_Engine();

      if ( defined( 'WP_CLI' ) && WP_CLI ) {
          /**
           * Says hello.
           *
           * ## OPTIONS
           *
           * <name>
           * : Who to greet.
           */
          WP_CLI::add_command(
              'hello',
              static function ( $args ) {
                  WP_CLI::line( "Hello {$args[0]}" );
              }
          );
      }
      """

    When I run `wp help hello`
    Then STDOUT should contain:
      """
      wp hello <name>
      """
    And STDERR should be empty

  Scenario: Self-unregistering autoloaders are not resurrected when loading WordPress
    Given a WP installation
    And a oneshot-wp-autoloaders.php file:
      """
      <?php
      function wpcli_test_oneshot_config_autoload( $class_name ) {
          if ( 'WP_CLI_Test_Trigger_Config_Oneshot' === $class_name ) {
              spl_autoload_unregister( 'wpcli_test_oneshot_config_autoload' );
          }
      }

      function wpcli_test_oneshot_settings_autoload( $class_name ) {
          if ( 'WP_CLI_Test_Trigger_Settings_Oneshot' === $class_name ) {
              spl_autoload_unregister( 'wpcli_test_oneshot_settings_autoload' );
          }
      }

      spl_autoload_register( 'wpcli_test_oneshot_config_autoload', true, false );
      spl_autoload_register( 'wpcli_test_oneshot_settings_autoload', true, false );
      """
    And a trigger-config-oneshot.php file:
      """
      <?php
      class_exists( 'WP_CLI_Test_Trigger_Config_Oneshot' );
      spl_autoload_register( static function ( $class_name ) {}, true, true );
      """
    And "<?php" replaced with "<?php require __DIR__ . '/trigger-config-oneshot.php';" in the wp-config.php file
    And a wp-content/mu-plugins/trigger-settings-oneshot.php file:
      """
      <?php
      class_exists( 'WP_CLI_Test_Trigger_Settings_Oneshot' );
      """
    And a check-oneshot.php file:
      """
      <?php
      $autoloaders = spl_autoload_functions() ?: [];
      if ( in_array( 'wpcli_test_oneshot_config_autoload', $autoloaders, true ) ) {
          WP_CLI::error( 'Config one-shot autoloader was resurrected.' );
      }
      if ( in_array( 'wpcli_test_oneshot_settings_autoload', $autoloaders, true ) ) {
          WP_CLI::error( 'Settings one-shot autoloader was resurrected.' );
      }
      WP_CLI::success( 'One-shot autoloaders remained unregistered.' );
      """

    When I run `wp --require=oneshot-wp-autoloaders.php eval-file check-oneshot.php`
    Then STDOUT should contain:
      """
      Success: One-shot autoloaders remained unregistered.
      """
    And STDERR should be empty
