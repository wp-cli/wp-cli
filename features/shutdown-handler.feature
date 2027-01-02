@require-wp-5.2
Feature: Shutdown handler suggests workarounds for plugin/theme errors

  Background:
    Given a WP installation
    And a session_no file:
      """
      n
      """
    And a session_yes file:
      """
      y
      """

  Scenario: Fatal error in plugin triggers shutdown handler with suggestion
    Given a wp-content/plugins/error-plugin/error-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Error Plugin
       */
      // Working plugin initially
      """

    When I run `wp plugin activate error-plugin`
    Then STDOUT should contain:
      """
      Success:
      """

    Given a wp-content/plugins/error-plugin/error-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Error Plugin
       */
      // This will cause a fatal error
      call_to_undefined_function();
      """

    When I try `WP_CLI_ERROR_RERUN=prompt wp plugin list < session_yes`
    Then STDERR should contain:
      """
      critical error
      """
    And STDERR should contain:
      """
      --skip-plugins=error-plugin
      """
    And STDOUT should contain:
      """
      Rerunning command with --skip-plugins=error-plugin...
      """

  Scenario: Fatal error in plugin suggests correct plugin name
    Given a wp-content/plugins/my-problematic-plugin/plugin.php file:
      """
      <?php
      /**
       * Plugin Name: My Problematic Plugin
       */
      // Working plugin initially
      """

    When I run `wp plugin activate my-problematic-plugin`
    Then STDOUT should contain:
      """
      Success:
      """

    Given a wp-content/plugins/my-problematic-plugin/plugin.php file:
      """
      <?php
      /**
       * Plugin Name: My Problematic Plugin
       */
      trigger_error( 'Fatal error', E_USER_ERROR );
      """

    When I try `WP_CLI_ERROR_RERUN=prompt wp plugin list < session_yes`
    Then STDERR should contain:
      """
      critical error
      """
    And STDERR should contain:
      """
      --skip-plugins=my-problematic-plugin
      """
    And STDOUT should contain:
      """
      Rerunning command with --skip-plugins=my-problematic-plugin...
      """

  Scenario: Fatal error in mu-plugin triggers shutdown handler
    Given a wp-content/mu-plugins/error-mu-plugin.php file:
      """
      <?php
      // This will cause a fatal error
      call_to_undefined_mu_function();
      """

    When I try `WP_CLI_ERROR_RERUN=prompt wp plugin list < session_yes`
    Then STDERR should contain:
      """
      critical error
      """
    And STDERR should contain:
      """
      This error may have been caused by the must-use plugin error-mu-plugin.
      Must-use plugins cannot be skipped with --skip-plugins.
      """
    And STDERR should not contain:
      """
      --skip-plugins=error-mu-plugin
      """
    And STDOUT should not contain:
      """
      Rerunning command
      """

  Scenario: Fatal error in theme triggers shutdown handler with suggestion
    Given a wp-content/themes/error-theme/style.css file:
      """
      /*
      Theme Name: Error Theme
      */
      """
    And a wp-content/themes/error-theme/index.php file:
      """
      <?php
      // Minimal theme file
      """
    And a wp-content/themes/error-theme/functions.php file:
      """
      <?php
      // Working theme initially
      """

    When I run `wp theme activate error-theme`
    Then STDOUT should contain:
      """
      Success:
      """

    Given a wp-content/themes/error-theme/functions.php file:
      """
      <?php
      // This will cause a fatal error
      call_to_undefined_theme_function();
      """

    When I try `WP_CLI_ERROR_RERUN=prompt wp theme list < session_yes`
    Then STDERR should contain:
      """
      critical error
      """
    And STDERR should contain:
      """
      --skip-themes=error-theme
      """
    And STDOUT should contain:
      """
      Rerunning command with --skip-themes=error-theme...
      """

  Scenario: No suggestion for errors outside plugins/themes
    When I try `WP_CLI_ERROR_RERUN=prompt wp eval "call_to_undefined_function();" < session_yes`
    Then STDERR should contain:
      """
      This error may have been caused by a theme or plugin
      """

  Scenario: Parse error in plugin triggers shutdown handler
    Given a wp-content/plugins/syntax-error-plugin/plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Syntax Error Plugin
       */
      // Working plugin initially
      """

    When I run `wp plugin activate syntax-error-plugin`
    Then STDOUT should contain:
      """
      Success:
      """

    Given a wp-content/plugins/syntax-error-plugin/plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Syntax Error Plugin
       */
      // Missing semicolon causes parse error
      $var = 'test'
      """

    When I try `WP_CLI_ERROR_RERUN=prompt wp plugin list < session_yes`
    Then STDERR should contain:
      """
      critical error
      """
    And STDERR should contain:
      """
      --skip-plugins=syntax-error-plugin
      """
    And STDOUT should contain:
      """
      Rerunning command with --skip-plugins=syntax-error-plugin...
      """

  Scenario: Parse error in mu-plugin triggers shutdown handler
    Given a wp-content/mu-plugins/syntax-error-mu-plugin.php file:
      """
      <?php
      // Missing semicolon causes parse error
      $var = 'test'
      """

    When I try `WP_CLI_ERROR_RERUN=prompt wp plugin list < session_yes`
    Then STDERR should contain:
      """
      critical error
      """
    And STDERR should contain:
      """
      This error may have been caused by the must-use plugin syntax-error-mu-plugin.
      Must-use plugins cannot be skipped with --skip-plugins.
      """
    And STDERR should not contain:
      """
      --skip-plugins=syntax-error-mu-plugin
      """
    And STDOUT should not contain:
      """
      Rerunning command
      """

  Scenario: Automatic rerun with WP_CLI_ERROR_RERUN=no disables prompting
    Given a wp-content/plugins/broken-plugin/broken-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Broken Plugin
       */
      // Working initially
      """

    When I run `wp plugin activate broken-plugin`
    Then STDOUT should contain:
      """
      Success:
      """

    Given a wp-content/plugins/broken-plugin/broken-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Broken Plugin
       */
      call_to_undefined();
      """

    When I try `WP_CLI_ERROR_RERUN=no wp plugin list`
    Then STDERR should contain:
      """
      --skip-plugins=broken-plugin
      """
    And STDERR should not contain:
      """
      Would you like to run the command again
      """

  Scenario: No prompting when not running interactively
    Given a wp-content/plugins/non-interactive-plugin/non-interactive-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Non Interactive Plugin
       */
      // Working initially
      """

    When I run `wp plugin activate non-interactive-plugin`
    Then STDOUT should contain:
      """
      Success:
      """

    Given a wp-content/plugins/non-interactive-plugin/non-interactive-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Non Interactive Plugin
       */
      call_to_undefined_non_interactive();
      """

    When I try `wp plugin list`
    Then STDERR should contain:
      """
      --skip-plugins=non-interactive-plugin
      """
    And STDOUT should not contain:
      """
      Would you like to run the command again
      """
    And STDOUT should not contain:
      """
      Rerunning command with
      """
    # The exact code differs per PHP version: PHP < 8.0 keeps the fatal error's
    # 255 while PHP >= 8.0 lets the shutdown handler's exit(1) take over.
    And the return code should not be 0

  Scenario: Automatic rerun with WP_CLI_ERROR_RERUN=yes automatically reruns without prompting
    Given a wp-content/plugins/broken-plugin-yes/broken-plugin-yes.php file:
      """
      <?php
      /**
       * Plugin Name: Broken Plugin Yes
       */
      // Working initially
      """

    When I run `wp plugin activate broken-plugin-yes`
    Then STDOUT should contain:
      """
      Success:
      """

    Given a wp-content/plugins/broken-plugin-yes/broken-plugin-yes.php file:
      """
      <?php
      /**
       * Plugin Name: Broken Plugin Yes
       */
      call_to_undefined_yes();
      """

    When I try `WP_CLI_ERROR_RERUN=yes wp plugin list`
    Then STDOUT should contain:
      """
      Rerunning command with --skip-plugins=broken-plugin-yes...
      """
    And STDERR should not contain:
      """
      Would you like to run the command again
      """

  Scenario: Pre-WordPress fatal error with display_errors disabled is handled safely without undefined function error
    Given a pre-load-error.php file:
      """
      <?php
      // phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed
      ini_set( 'display_errors', 0 );
      trigger_error( 'Pre-WordPress fatal error occurred', E_USER_ERROR );
      """

    When I try `wp --require=pre-load-error.php eval ""`
    Then STDERR should contain:
      """
      There has been a critical error on this website.
      """
    And STDERR should contain:
      """
      Pre-WordPress fatal error occurred
      """

  Scenario: Shutdown functions of plugins run when the rerun is declined
    Given a wp-content/plugins/shutdown-plugin/shutdown-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Shutdown Plugin
       */
      // Working initially
      """

    When I run `wp plugin activate shutdown-plugin`
    Then STDOUT should contain:
      """
      Success:
      """

    Given a wp-content/plugins/shutdown-plugin/shutdown-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Shutdown Plugin
       */
      register_shutdown_function(
          static function () {
              file_put_contents( ABSPATH . 'shutdown-ran.txt', 'yes' );
          }
      );
      call_to_undefined();
      """

    When I try `WP_CLI_ERROR_RERUN=prompt wp option get home < session_no`
    Then STDERR should contain:
      """
      --skip-plugins=shutdown-plugin
      """
    And STDOUT should contain:
      """
      Would you like to run the command again
      """
    And STDOUT should not contain:
      """
      Rerunning command with
      """
    And the shutdown-ran.txt file should exist

  Scenario: Shutdown functions of plugins run before the command is rerun
    Given a wp-content/plugins/shutdown-rerun-plugin/shutdown-rerun-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Shutdown Rerun Plugin
       */
      // Working initially
      """

    When I run `wp plugin activate shutdown-rerun-plugin`
    Then STDOUT should contain:
      """
      Success:
      """

    Given a wp-content/plugins/shutdown-rerun-plugin/shutdown-rerun-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Shutdown Rerun Plugin
       */
      register_shutdown_function(
          static function () {
              file_put_contents( ABSPATH . 'shutdown-ran.txt', 'yes' );
          }
      );
      call_to_undefined();
      """

    When I try `WP_CLI_ERROR_RERUN=prompt wp option get home < session_yes`
    Then STDERR should contain:
      """
      --skip-plugins=shutdown-rerun-plugin
      """
    And STDOUT should contain:
      """
      Would you like to run the command again
      """
    And STDOUT should contain:
      """
      Rerunning command with --skip-plugins=shutdown-rerun-plugin...
      """
    And the shutdown-ran.txt file should exist

  Scenario: Fatal error after output is reported and shutdown functions of plugins run
    Given a wp-content/plugins/late-error-plugin/late-error-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Late Error Plugin
       */
      // Working initially
      """

    When I run `wp plugin activate late-error-plugin`
    Then STDOUT should contain:
      """
      Success:
      """

    Given a wp-content/plugins/late-error-plugin/late-error-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Late Error Plugin
       */
      register_shutdown_function(
          static function () {
              file_put_contents( ABSPATH . 'shutdown-ran.txt', 'yes' );
          }
      );
      echo "Some output\n";
      flush();
      call_to_undefined();
      """

    When I try `WP_CLI_ERROR_RERUN=prompt wp option get home < session_no`
    Then STDERR should contain:
      """
      --skip-plugins=late-error-plugin
      """
    And STDOUT should contain:
      """
      Would you like to run the command again
      """
    And the shutdown-ran.txt file should exist

  Scenario: Fatal error is still reported when a shutdown function of a plugin raises a warning
    Given a wp-content/plugins/shutdown-warning-plugin/shutdown-warning-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Shutdown Warning Plugin
       */
      // Working initially
      """

    When I run `wp plugin activate shutdown-warning-plugin`
    Then STDOUT should contain:
      """
      Success:
      """

    Given a wp-content/plugins/shutdown-warning-plugin/shutdown-warning-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Shutdown Warning Plugin
       */
      register_shutdown_function(
          static function () {
              file_put_contents( ABSPATH . 'shutdown-ran.txt', 'yes' );
              trigger_error( 'Warning in a shutdown function', E_USER_WARNING );
          }
      );
      echo "Some output\n";
      flush();
      call_to_undefined();
      """

    When I try `WP_CLI_ERROR_RERUN=prompt wp option get home < session_no`
    Then STDERR should contain:
      """
      --skip-plugins=shutdown-warning-plugin
      """
    And STDOUT should contain:
      """
      Would you like to run the command again
      """
    And STDOUT should not contain:
      """
      Rerunning command with
      """
    And the shutdown-ran.txt file should exist
