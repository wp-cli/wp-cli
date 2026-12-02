Feature: Load WP-CLI

  Scenario: A plugin calling wp_signon() shouldn't fatal
    Given a WP installation
    And I run `wp user create testuser test@example.org --user_pass=testuser`
    And a wp-content/mu-plugins/test.php file:
      """
      <?php
      add_action(
          'plugins_loaded',
          function () {
              wp_signon(
                  array(
                      'user_login'    => 'testuser',
                      'user_password' => 'testuser',
                  )
              );
          }
      );
      """

    When I run `wp option get home`
    Then STDOUT should not be empty

  Scenario: A command loaded before WordPress then calls WordPress to load
    Given a WP installation
    And a custom-cmd.php file:
      """
      <?php
      class Load_WordPress_Command_Class extends WP_CLI_Command {

          /**
           * @when before_wp_load
           */
          public function __invoke() {
              if ( ! function_exists( 'update_option' ) ) {
                  WP_CLI::log( 'WordPress not loaded.' );
              }
              WP_CLI::get_runner()->load_wordpress();
              if ( function_exists( 'update_option' ) ) {
                  WP_CLI::log( 'WordPress loaded!' );
              }
              WP_CLI::get_runner()->load_wordpress();
              WP_CLI::log( 'load_wordpress() can safely be called twice.' );
          }
      }
      WP_CLI::add_command( 'load-wordpress', 'Load_WordPress_Command_Class' );
      """

    When I run `wp --require=custom-cmd.php load-wordpress`
    Then STDOUT should be:
      """
      WordPress not loaded.
      WordPress loaded!
      load_wordpress() can safely be called twice.
      """

  Scenario: A command loaded before WordPress then calls WordPress to load, but WP doesn't exist
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      class Load_WordPress_Command_Class extends WP_CLI_Command {

          /**
           * @when before_wp_load
           */
          public function __invoke() {
              if ( ! function_exists( 'update_option' ) ) {
                  WP_CLI::log( 'WordPress not loaded.' );
              }
              WP_CLI::get_runner()->load_wordpress();
              if ( function_exists( 'update_option' ) ) {
                  WP_CLI::log( 'WordPress loaded!' );
              }
              WP_CLI::get_runner()->load_wordpress();
              WP_CLI::log( 'load_wordpress() can safely be called twice.' );
          }
      }
      WP_CLI::add_command( 'load-wordpress', 'Load_WordPress_Command_Class' );
      """

    When I try `wp --require=custom-cmd.php load-wordpress`
    Then STDOUT should be:
      """
      WordPress not loaded.
      """
    And STDERR should contain:
      """
      Error: This does not seem to be a WordPress installation.
      """

  # `wp db create` does not yet work on SQLite,
  # See https://github.com/wp-cli/db-command/issues/234
  @require-mysql
  Scenario: Globalize global variables in wp-config.php
    Given an empty directory
    And WP files
    And a wp-config-extra.php file:
      """
      $redis_server = 'foo';
      """

    When I run `wp config create {CORE_CONFIG_SETTINGS} --skip-check --extra-php < wp-config-extra.php`
    Then the wp-config.php file should contain:
      """
      $redis_server = 'foo';
      """

    When I run `wp db create`
    And I run `wp core install --url='localhost:8001' --title='Test' --admin_user=wpcli --admin_email=admin@example.com --admin_password=1`
    Then STDOUT should not be empty

    And a eval-redis-server.php file:
      """
      <?php
      echo $GLOBALS['redis_server'];
      """

    When I run `wp eval-file eval-redis-server.php`
    Then STDOUT should be:
      """
      foo
      """

  Scenario: Use a custom error code with WP_CLI::error()
    Given an empty directory
    And a exit-normal.php file:
      """
      <?php
      WP_CLI::error( 'This is return code 1.' );
      """
    And a exit-higher.php file:
      """
      <?php
      WP_CLI::error( 'This is return code 5.', 5 );
      """
    And a no-exit.php file:
      """
      <?php
      WP_CLI::error( 'This has no exit.', false );
      WP_CLI::error( 'So I can use multiple lines.', false );
      """

    When I try `wp --require=exit-normal.php`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: This is return code 1.
      """

    When I try `wp --require=exit-higher.php`
    Then the return code should be 5
    And STDERR should be:
      """
      Error: This is return code 5.
      """

    When I try `wp --require=no-exit.php`
    Then the return code should be 0
    And STDERR should be:
      """
      Error: This has no exit.
      Error: So I can use multiple lines.
      """

  Scenario: Debug flag shows backtrace on error
    Given an empty directory
    And a debug-error.php file:
      """
      <?php
      function my_custom_function() {
          WP_CLI::error( 'Test error message.' );
      }
      my_custom_function();
      """

    When I try `wp --require=debug-error.php --debug`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Test error message.
      """
    And STDERR should contain:
      """
      Script called exit from:
      """
    And STDERR should contain:
      """
      debug-error.php:
      """
    And STDERR should contain:
      """
      Backtrace:
      """

  Scenario: Debug flag shows backtrace on halt
    Given an empty directory
    And a debug-halt.php file:
      """
      <?php
      function trigger_halt() {
          WP_CLI::halt( 2 );
      }
      trigger_halt();
      """

    When I try `wp --require=debug-halt.php --debug`
    Then the return code should be 2
    And STDERR should contain:
      """
      Script called exit from:
      """
    And STDERR should contain:
      """
      debug-halt.php:
      """
    And STDERR should contain:
      """
      Backtrace:
      """

  Scenario: Without debug flag, no backtrace is shown
    Given an empty directory
    And a no-debug-error.php file:
      """
      <?php
      WP_CLI::error( 'Simple error.' );
      """

    When I try `wp --require=no-debug-error.php`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: Simple error.
      """

  Scenario: A plugin calling wp_redirect() shouldn't redirect
    Given a WP installation
    And a wp-content/mu-plugins/redirect.php file:
      """
      <?php
      add_action(
          'init',
          function () {
              wp_redirect( 'http://apple.com' );
          }
      );
      """

    When I try `wp option get home`
    Then STDERR should contain:
      """
      Warning: Some code is trying to do a URL redirect.
      """

  Scenario: A plugin calling wp_redirect() shouldn't redirect in admin context
    Given a WP installation
    And a wp-content/mu-plugins/redirect.php file:
      """
      <?php
      add_action(
          'init',
          function () {
              wp_redirect( 'http://apple.com' );
          }
      );
      """

    When I try `wp plugin list --debug=bootstrap`
    Then STDERR should contain:
      """
      Debug: Some code is trying to do a URL redirect.
      """

  Scenario: A plugin redirecting and exiting during admin context bootstrap should not fail silently
    Given a WP installation
    And a wp-content/mu-plugins/redirect-plugins-page.php file:
      """
      <?php
      add_action(
          'admin_init',
          function () {
              global $pagenow;
              if ( 'plugins.php' === $pagenow ) {
                  wp_redirect( 'https://example.org/custom-dashboard' );
                  exit;
              }
          }
      );
      """

    When I try `wp plugin list`
    Then the return code should be 1
    And STDOUT should be empty
    And STDERR should contain:
      """
      Error: The command did not run because WordPress stopped after a redirect to "https://example.org/custom-dashboard" triggered by the plugin "redirect-plugins-page". Try running the command again with --context=cli
      """

    When I run `wp plugin list --context=cli --field=name`
    Then STDOUT should contain:
      """
      akismet
      """

  Scenario: A plugin redirecting and exiting should not fail silently for commands that load WordPress themselves
    Given a WP installation
    And a wp-content/mu-plugins/redirect.php file:
      """
      <?php
      add_action(
          'init',
          function () {
              wp_redirect( 'https://example.org/elsewhere' );
              exit;
          }
      );
      """

    When I try `wp eval 'echo "Command ran";'`
    Then the return code should be 1
    And STDOUT should be empty
    And STDERR should contain:
      """
      Error: The command did not run because WordPress stopped after a redirect to "https://example.org/elsewhere" triggered by the plugin "redirect".
      """

  Scenario: Only the redirect preceding an exit during bootstrap should be reported
    Given a WP installation
    And a wp-content/mu-plugins/first.php file:
      """
      <?php
      add_action(
          'init',
          function () {
              wp_redirect( 'https://example.org/first' );
          }
      );
      """
    And a wp-content/mu-plugins/second.php file:
      """
      <?php
      add_action(
          'admin_init',
          function () {
              wp_redirect( 'https://example.org/second' );
              exit;
          }
      );
      """

    When I try `wp plugin list`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The command did not run because WordPress stopped after a redirect to "https://example.org/second" triggered by the plugin "second".
      """

  Scenario: A redirect and exit after WordPress has loaded should not be reported as a bootstrap problem
    Given a WP installation

    When I try `wp eval 'wp_redirect( "https://example.org/" ); exit;'`
    Then the return code should be 0
    And STDERR should not contain:
      """
      The command did not run
      """

  Scenario: A plugin redirecting and exiting during cli context bootstrap should not fail silently
    Given a WP installation
    And a wp-content/mu-plugins/redirect.php file:
      """
      <?php
      add_action(
          'init',
          function () {
              wp_redirect( 'http://apple.com' );
              exit;
          }
      );
      """

    When I try `wp option get home`
    Then the return code should be 1
    And STDOUT should be empty
    And STDERR should contain:
      """
      Warning: Some code is trying to do a URL redirect.
      """
    And STDERR should contain:
      """
      Error: The command did not run because WordPress stopped after a redirect to "http://apple.com" triggered by the plugin "redirect".
      """
    And STDERR should not contain:
      """
      --context=cli
      """

  Scenario: A redirect during bootstrap followed by an error should only report the error
    Given a WP installation
    And a wp-content/mu-plugins/redirect.php file:
      """
      <?php
      add_action(
          'init',
          function () {
              wp_redirect( 'http://apple.com' );
              wp_die( 'Something went wrong.' );
          }
      );
      """

    When I try `wp plugin list`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: Something went wrong.
      """

  Scenario: It should be possible to work on a site in maintenance mode
    Given a WP installation
    And a .maintenance file:
      """
      <?php
      $upgrading = time();
      """

    When I run `wp option get home`
    Then STDOUT should be:
      """
      https://example.com
      """

  @require-mysql
  Scenario: Handle error when WordPress cannot connect to the database host
    Given a WP installation
    And a invalid-host.php file:
      """
      <?php
      error_reporting( error_reporting() & ~E_NOTICE );
      define( 'DB_HOST', 'localghost' );
      """

    When I try `wp --require=invalid-host.php option get home`
    Then STDERR should contain:
      """
      Error: Error establishing a database connection.
      """

    When I try `wp --require=invalid-host.php option get home`
    Then STDERR should contain:
      """
      Error: Error establishing a database connection.
      """

  @require-php-8.0
  Scenario Outline: Leave out deprecation notices while testing, however reporting all errors is configured
    Given an empty directory
    # Declaring an optional parameter before a required one is deprecated as of PHP 8.0.
    And a deprecated.php file:
      """
      <?php
      function wp_cli_test_optional_before_required( $optional = null, $required ) {}
      echo 'done';
      """

    When I run `{INVOKE_WP_CLI_WITH_PHP_ARGS--derror_reporting=<error_reporting>} eval-file deprecated.php --skip-wordpress`
    Then STDOUT should be:
      """
      done
      """
    And STDERR should be empty

    Examples:
      | error_reporting |
      | E_ALL           |
      | -1              |

  Scenario: Allow WP_CLI hooks to pass arguments to callbacks
    Given an empty directory
    And a my-command.php file:
      """
      <?php

      WP_CLI::add_hook(
          'foo',
          function ( $bar ) {
              WP_CLI::log( $bar );
          }
      );
      WP_CLI::add_command(
          'my-command',
          function ( $args ) {
              WP_CLI::do_hook( 'foo', $args[0] );
          },
          array( 'when' => 'before_wp_load' )
      );
      """

    When I run `wp --require=my-command.php my-command bar`
    Then STDOUT should be:
      """
      bar
      """
    And STDERR should be empty

  Scenario: WP-CLI sets $table_prefix appropriately on multisite
    Given a WP multisite installation
    And I run `wp site create --slug=first`
    And a eval-table-prefix.php file:
      """
      <?php
      global $table_prefix;
      echo $table_prefix;
      """
    And a eval-blog-id.php file:
      """
      <?php
      global $blog_id;
      echo $blog_id;
      """

    When I run `wp eval-file eval-table-prefix.php`
    Then STDOUT should be:
      """
      wp_
      """

    When I run `wp eval-file eval-blog-id.php`
    Then STDOUT should be:
      """
      1
      """

    When I run `wp --url=example.com/first eval-file eval-table-prefix.php`
    Then STDOUT should be:
      """
      wp_2_
      """

    When I run `wp --url=example.com/first eval-file eval-blog-id.php`
    Then STDOUT should be:
      """
      2
      """

  Scenario: Use --assume-https to preserve HTTPS scheme in URL functions
    Given a WP multisite installation
    And I run `wp option update siteurl https://example.com`
    And these setup commands:
      | command                                           |
      | wp site option update siteurl https://example.com |
      | wp site option update home https://example.com    |

    When I run `wp option get siteurl`
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `wp --assume-https site list --field=url`
    Then STDOUT should be:
      """
      https://example.com/
      """

    When I run `wp --assume-https eval "echo site_url();"`
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `wp --assume-https eval "echo home_url();"`
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `wp --assume-https eval "echo network_site_url();"`
    Then STDOUT should be:
      """
      https://example.com/
      """

    When I run `wp --assume-https eval "echo network_home_url();"`
    Then STDOUT should be:
      """
      https://example.com/
      """

  # `wp db reset` does not yet work on SQLite,
  # See https://github.com/wp-cli/db-command/issues/234
  @require-mysql
  Scenario: Show error message when site isn't found and there aren't additional prefixes.
    Given a WP installation
    And I run `wp db reset --yes`

    When I try `wp option get home`
    Then STDERR should be:
      """
      Error: The site you have requested is not installed.
      Run `wp core install` to create database tables.
      """
    And STDOUT should be empty

  @skip-object-cache
  Scenario: Show potential table prefixes when site isn't found, single site.
    Given a WP installation
    And "$table_prefix = 'wp_';" replaced with "$table_prefix = 'cli_';" in the wp-config.php file

    When I try `wp option get home`
    Then STDERR should be:
      """
      Error: The site you have requested is not installed.
      Your table prefix is 'cli_'. Found installation with table prefix: wp_.
      Or, run `wp core install` to create database tables.
      """
    And STDOUT should be empty

    # Use try to cater for wp-db errors in old WPs.
    When I try `wp core install --url=example.com --title=example --admin_user=wpcli --admin_email=wpcli@example.com`
    Then STDOUT should contain:
      """
      Success:
      """
    And the return code should be 0

    Given "$table_prefix = 'cli_';" replaced with "$table_prefix = 'test_';" in the wp-config.php file

    When I try `wp option get home`
    Then STDERR should be:
      """
      Error: The site you have requested is not installed.
      Your table prefix is 'test_'. Found installations with table prefix: cli_, wp_.
      Or, run `wp core install` to create database tables.
      """
    And STDOUT should be empty

  # `wp db query` does not yet work on SQLite,
  # See https://github.com/wp-cli/db-command/issues/234
  @require-mysql
  Scenario: Display a more helpful error message when site can't be found
    Given a WP multisite installation
    And "define( 'DOMAIN_CURRENT_SITE', 'example.com' );" replaced with "define( 'DOMAIN_CURRENT_SITE', 'example.org' );" in the wp-config.php file

    When I try `wp option get home`
    Then STDERR should be:
      """
      Error: Site 'example.org/' not found. Verify DOMAIN_CURRENT_SITE matches an existing site or use `--url=<url>` to override.
      """

    When I try `wp option get home --url=example.io`
    Then STDERR should be:
      """
      Error: Site 'example.io' not found. Verify `--url=<url>` matches an existing site.
      """

    Given "define( 'DOMAIN_CURRENT_SITE', 'example.org' );" replaced with " " in the wp-config.php file
    # WP < 5.0 have bug which will not find a blog given an empty domain unless wp_blogs.domain empty which was (partly) addressed by https://core.trac.wordpress.org/ticket/42299
    # So empty wp_blogs.domain to make behavior consistent across WP versions.
    And I run `wp db query 'UPDATE wp_blogs SET domain = NULL'`

    When I run `cat wp-config.php`
    Then STDOUT should not contain:
      """
      DOMAIN_CURRENT_SITE
      """

    # This will work as finds blog with empty domain and thus uses `home` option.
    # Expect a warning from WP core for PHP 8+.
    When I try `wp option get home`
    Then STDOUT should be:
      """
      https://example.com
      """

    # Undo above.
    Given I run `wp db query 'UPDATE wp_blogs SET domain = "example.com"'`

    When I try `wp option get home --url=example.io`
    Then STDERR should be:
      """
      Error: Site 'example.io' not found. Verify `--url=<url>` matches an existing site.
      """

  # `wp db query` does not yet work on SQLite,
  # See https://github.com/wp-cli/db-command/issues/234
  @require-mysql
  Scenario: Show detailed error when multisite network is not found
    Given a WP multisite installation
    And a force-network-not-found.php file:
      """
      <?php
      // Force ms_not_installed() to be triggered by returning empty network
      WP_CLI::add_wp_hook(
          'the_networks',
          static function () {
              return [];
          }
      );
      """
    And I run `wp config delete DOMAIN_CURRENT_SITE --type=constant`

    # This should trigger ms_not_installed() which now shows detailed error
    # because we set current_screen to make is_admin() return true
    When I try `wp --require=force-network-not-found.php option get home`
    Then STDERR should contain:
      """
      Error establishing a database connection.
      """
    And STDERR should contain:
      """
      If your site does not display, please contact the owner of this network.
      """

  # `wp db query` does not yet work on SQLite,
  # See https://github.com/wp-cli/db-command/issues/234
  @require-mysql
  Scenario: Show detailed error when hitting ms_network_not_found
    Given a WP multisite installation
    And a force-network-not-found.php file:
      """
      <?php
      // Force ms_not_installed() to be triggered by returning empty network
      WP_CLI::add_wp_hook(
          'the_networks',
          static function () {
              return [
                  new \WP_Network( new stdClass() ),
                  new \WP_Network( new stdClass() ),
              ];
          }
      );
      """
    And I run `wp config delete DOMAIN_CURRENT_SITE --type=constant`

    # This should trigger ms_not_installed() which now shows detailed error
    # because we set current_screen to make is_admin() return true
    When I try `wp --require=force-network-not-found.php option get home`
    Then STDERR should contain:
      """
      Error: Network not found. Verify the network exists in the database or run `wp core multisite-install`.
      """

  Scenario: Don't show 'sitecategories' table unless global terms are enabled
    Given a WP multisite installation

    When I run `wp db tables`
    Then STDOUT should not contain:
      """
      wp_sitecategories
      """

    When I run `wp db tables --network`
    Then STDOUT should not contain:
      """
      wp_sitecategories
      """

  Scenario: WP-CLI autoloaders take precedence over plugin autoloaders after WordPress loads
    Given a WP installation
    And a wp-content/mu-plugins/prepend-autoloader.php file:
      """
      <?php
      // Simulate a plugin that prepends its own autoloader.
      function wpcli_test_mu_autoload( $class ) {
          // This intentionally does nothing but exists to be prepended.
      }

      spl_autoload_register(
          'wpcli_test_mu_autoload',
          true,
          true
      );
      """

    And a check-autoloaders.php file:
      """
      <?php
      $autoloaders  = spl_autoload_functions();
      $first        = $autoloaders[0];
      $plugin_index = array_search( 'wpcli_test_mu_autoload', $autoloaders, true );
      echo ( $plugin_index !== false && 0 !== $plugin_index ) ? 'WP-CLI autoloader is first' : 'Plugin autoloader is first';
      """
    When I run `wp eval-file check-autoloaders.php`
    Then STDOUT should contain:
      """
      WP-CLI autoloader is first
      """
