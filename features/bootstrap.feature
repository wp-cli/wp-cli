Feature: Bootstrap WP-CLI

  Background:
    When I run `wp package path`
    And save STDOUT as {PACKAGE_PATH}
    And I run `rm -rf {PACKAGE_PATH}/vendor`
    And I run `rm -rf {PACKAGE_PATH}/composer.json`
    And I run `rm -rf {PACKAGE_PATH}/composer.lock`

  @less-than-php-7.4 @require-opcache-save-comments
  Scenario: Basic Composer stack
    Given an empty directory
    And a composer.json file:
      """
      {
          "name": "wp-cli/composer-test",
          "type": "project",
          "require": {
              "wp-cli/wp-cli": "2.11.0"
          }
      }
      """
    # Note: Composer outputs messages to stderr.
    And I run `composer install --no-interaction 2>&1`

    When I run `vendor/bin/wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI 2.11.0
      """

  Scenario: Composer stack with override requirement before WP-CLI
    Given a WP installation
    And a composer.json file:
      """
      {
        "name": "wp-cli/composer-test",
        "type": "project",
        "minimum-stability": "dev",
        "prefer-stable": true,
        "repositories": [
          {
            "type": "path",
            "url": "./override",
            "options": {
                "symlink": false
            }
          }
        ],
        "require": {
          "wp-cli/override": "*",
          "wp-cli/wp-cli": "dev-main"
        }
      }
      """
    And a override/override.php file:
      """
      <?php
      if ( ! class_exists( 'WP_CLI' ) ) {
          return;
      }
      // Override bundled command.
      WP_CLI::add_command( 'eval', 'Custom_Eval_Command', array( 'when' => 'before_wp_load' ) );
      """
    And a override/src/Custom_Eval_Command.php file:
      """
      <?php
      class Custom_Eval_Command extends WP_CLI_Command {
          public function __invoke() {
              WP_CLI::success( 'WP-Override-Eval' );
          }
      }
      """
    And a override/composer.json file:
      """
      {
        "name": "wp-cli/override",
        "description": "A command that overrides the 'eval' command.",
        "autoload": {
          "psr-4": { "": "src/" },
          "files": [ "override.php" ]
        },
        "extra": {
          "commands": [
            "eval"
          ]
        }
     }
      """
    And I run `composer install --no-interaction 2>&1`

    When I run `vendor/bin/wp eval "\WP_CLI::Success( 'WP-Standard-Eval' );"`
    Then STDOUT should contain:
      """
      Success: WP-Override-Eval
      """

  Scenario: Override command bundled with current source

    Given a WP installation
    And a override/override.php file:
      """
      <?php
      if ( ! class_exists( 'WP_CLI' ) ) {
          return;
      }
      $autoload = __DIR__ . '/vendor/autoload.php';
      if ( file_exists( $autoload ) && ! class_exists( 'Custom_CLI_Command' ) ) {
          require_once $autoload;
      }
      // Override framework command.
      WP_CLI::add_command( 'cli', 'Custom_CLI_Command', array( 'when' => 'before_wp_load' ) );
      // Override bundled command.
      WP_CLI::add_hook(
          'after_add_command:eval',
          static function () {
              static $added = false;
              if ( ! $added ) {
                  $added = true;
                  WP_CLI::add_command( 'eval', 'Custom_Eval_Command', array( 'when' => 'before_wp_load' ) );
              }
          }
      );
      """
    And a override/src/Custom_CLI_Command.php file:
      """
      <?php
      class Custom_CLI_Command extends WP_CLI_Command {
          public function version() {
              WP_CLI::success( 'WP-Override-CLI' );
          }
      }
      """
    And a override/src/Custom_Eval_Command.php file:
      """
      <?php
      class Custom_Eval_Command extends WP_CLI_Command {
          public function __invoke() {
              WP_CLI::success( 'WP-Override-Eval' );
          }
      }
      """
    And a override/composer.json file:
      """
      {
        "name": "wp-cli/override",
        "description": "A command that overrides the bundled 'cli' and 'eval' commands.",
        "autoload": {
          "psr-4": { "": "src/" },
          "files": [ "override.php" ]
        },
        "extra": {
          "commands": [
            "cli",
            "eval"
          ]
        }
      }
      """
    And I run `composer install --working-dir={RUN_DIR}/override --no-interaction 2>&1`

    When I run `wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """

    When I run `wp eval "\WP_CLI::Success( 'WP-Standard-Eval' );"`
    Then STDOUT should contain:
      """
      Success: WP-Standard-Eval
      """

    When I run `wp --require=override/override.php cli version`
    Then STDOUT should contain:
      """
      WP-Override-CLI
      """

    When I run `wp --require=override/override.php eval "\WP_CLI::Success( 'WP-Standard-Eval' );"`
    Then STDOUT should contain:
      """
      Success: WP-Override-Eval
      """

  Scenario: Override command through package manager

    Given a WP installation
    And a override/override.php file:
      """
      <?php
      if ( ! class_exists( 'WP_CLI' ) ) {
          return;
      }
      $autoload = __DIR__ . '/vendor/autoload.php';
      if ( file_exists( $autoload ) && ! class_exists( 'Custom_CLI_Command' ) ) {
          require_once $autoload;
      }
      // Override framework command.
      WP_CLI::add_command( 'cli', 'Custom_CLI_Command', array( 'when' => 'before_wp_load' ) );
      // Override bundled command.
      WP_CLI::add_hook(
          'after_add_command:eval',
          static function () {
              static $added = false;
              if ( ! $added ) {
                  $added = true;
                  WP_CLI::add_command( 'eval', 'Custom_Eval_Command', array( 'when' => 'before_wp_load' ) );
              }
          }
      );
      """
    And a override/src/Custom_CLI_Command.php file:
      """
      <?php
      class Custom_CLI_Command extends WP_CLI_Command {
          public function version() {
              WP_CLI::success( 'WP-Override-CLI' );
          }
      }
      """
    And a override/src/Custom_Eval_Command.php file:
      """
      <?php
      class Custom_Eval_Command extends WP_CLI_Command {
          public function __invoke() {
              WP_CLI::success( 'WP-Override-Eval' );
          }
      }
      """
    And a override/composer.json file:
      """
      {
        "name": "wp-cli/override",
        "description": "A command that overrides the bundled 'cli' and 'eval' commands.",
        "autoload": {
          "psr-4": { "": "src/" },
          "files": [ "override.php" ]
        },
        "extra": {
          "commands": [
            "cli",
            "eval"
          ]
        }
      }
      """
    And I run `wp package install {RUN_DIR}/override`

    When I run `wp cli version --skip-packages`
    Then STDOUT should contain:
      """
      WP-CLI
      """

    When I run `wp eval "\WP_CLI::Success( 'WP-Standard-Eval' );" --skip-packages`
    Then STDOUT should contain:
      """
      Success: WP-Standard-Eval
      """

    When I run `wp cli version`
    Then STDOUT should contain:
      """
      WP-Override-CLI
      """

    When I run `wp eval "\WP_CLI::Success( 'WP-Standard-Eval' );"`
    Then STDOUT should contain:
      """
      Success: WP-Override-Eval
      """

  Scenario: Extend existing bundled command through package manager

    Given a WP installation
    And a override/override.php file:
      """
      <?php
      if ( ! class_exists( 'WP_CLI' ) ) {
          return;
      }

      WP_CLI::add_hook(
          'before_wp_load',
          static function () {
              WP_CLI::add_command( 'plugin', 'My_Extended_Plugin_Command' );
          }
      );
      """
    And a override/src/My_Extended_Plugin_Command.php file:
      """
      <?php
      class My_Extended_Plugin_Command extends Plugin_Command {
          public function install( $args, $assoc_args ) {
              WP_CLI::error( 'Plugin installation has been disabled.' );
          }
      }
      """
    And a override/composer.json file:
      """
      {
        "name": "wp-cli/override",
        "description": "A command that extends the bundled 'plugin' command.",
        "autoload": {
          "psr-4": { "": "src/" },
          "files": [ "override.php" ]
        },
        "extra": {
          "commands": [
            "plugin"
          ]
        }
      }
      """
    And I run `wp package install {RUN_DIR}/override`

    When I try `wp plugin install duplicate-post`
    Then STDERR should contain:
      """
      Error: Plugin installation has been disabled.
      """

    When I run `wp plugin list`
    Then STDOUT should contain:
      """
      hello
      """

  Scenario: Define constant before running a command

    Given a WP installation

    # Expect a warning from WP core for PHP 8+.
    When I try `wp --exec="define( 'WP_ADMIN', true );" eval "echo WP_ADMIN;"`
    Then STDOUT should contain:
      """
      1
      """

  Scenario: Composer stack with both WordPress and wp-cli as dependencies (command line)
    Given a WP installation with Composer
    And a dependency on current wp-cli
    # Redirect STDERR to STDOUT as Composer produces non-error output on STDERR
    And I run `composer require wp-cli/entity-command --with-all-dependencies --no-interaction 2>&1`

    When I run `vendor/bin/wp option get blogname`
    Then STDOUT should contain:
      """
      WP CLI Site with both WordPress and wp-cli as Composer dependencies
      """

  Scenario: Composer stack with both WordPress and wp-cli as dependencies (web)
    Given a WP installation with Composer
    And a dependency on current wp-cli
    And a fetch.php file:
      """
      <?php
      echo (string) file_get_contents( 'http://localhost:8080/' );
      """
    And a PHP built-in web server to serve 'WordPress'
    Then the HTTP status code should be 200

    When I run `php fetch.php`
    Then STDOUT should contain:
      """
      WP CLI Site with both WordPress and wp-cli as Composer dependencies
      """

  Scenario: Composer stack with both WordPress and wp-cli as dependencies and a custom vendor directory
    Given a WP installation with Composer and a custom vendor directory 'vendor-custom'
    And a dependency on current wp-cli
    # Redirect STDERR to STDOUT as Composer produces non-error output on STDERR
    And I run `composer require wp-cli/entity-command --with-all-dependencies --no-interaction 2>&1`

    When I run `vendor-custom/bin/wp option get blogname`
    Then STDOUT should contain:
      """
      WP CLI Site with both WordPress and wp-cli as Composer dependencies
      """

  Scenario: Setting an environment variable passes the value through
    Given an empty directory
    And WP files
    And a database
    And a env-var.php file:
      """
      <?php
      putenv( 'WP_CLI_TEST_ENV_VAR=foo' );
      """
    And a wp-cli.yml file:
      """
      config create:
        extra-php: |
          require_once __DIR__ . '/env-var.php';
          define( 'WP_CLI_TEST_CONSTANT', getenv( 'WP_CLI_TEST_ENV_VAR' ) );
      """

    When I run `wp config create --skip-check {CORE_CONFIG_SETTINGS}`
    Then STDOUT should contain:
      """
      Success:
      """

    # Use try to cater for wp-db errors in old WPs.
    When I try `wp core install --url=example.com --title=example --admin_user=example --admin_email=example@example.org`
    Then STDOUT should contain:
      """
      Success:
      """
    And the return code should be 0

    When I run `wp eval "echo constant( 'WP_CLI_TEST_CONSTANT' );"`
    Then STDOUT should be:
      """
      foo
      """

  Scenario: Run cache flush on ms_site_not_found
    Given a WP multisite installation
    And a wp-cli.yml file:
      """
      url: invalid.com
      """
    When I try `wp package install wp-cli/cache-command`
    Then the return code should be 0

    When I try `wp cache add foo bar`
    Then STDERR should contain:
      """
      Error: Site 'invalid.com' not found.
      """
    And the return code should be 1

    When I try `wp cache flush --url=invalid.com`
    Then STDOUT should contain:
      """
      Success: The cache was flushed.
      """
    And the return code should be 0

  # `wp search-replace` does not yet support SQLite
  # See https://github.com/wp-cli/search-replace-command/issues/190
  @require-mysql
  Scenario: Run search-replace on ms_site_not_found
    Given a WP multisite installation
    And a wp-cli.yml file:
      """
      url: invalid.com
      """
    When I try `wp package install wp-cli/search-replace-command`
    Then the return code should be 0

    When I try `wp search-replace foo bar`
    Then STDERR should contain:
      """
      Error: Site 'invalid.com' not found.
      """
    And the return code should be 1

    When I run `wp option update test_key "[\"foo\"]" --format=json --url=example.com`
    Then STDOUT should contain:
      """
      Success:
      """

    # --network should permit search-replace
    When I run `wp search-replace foo bar --network`
    Then STDOUT should contain:
      """
      Success:
      """
    And the return code should be 0

    When I run `wp option update test_key "[\"foo\"]" --format=json --url=example.com`
    Then STDOUT should contain:
      """
      Success:
      """

    # --all-tables should permit search-replace
    When I run `wp search-replace foo bar --all-tables`
    Then STDOUT should contain:
      """
      Success:
      """
    And the return code should be 0

    When I run `wp option update test_key "[\"foo\"]" --format=json --url=example.com`
    Then STDOUT should contain:
      """
      Success:
      """

    # --all-tables-with-prefix should permit search-replace
    When I run `wp search-replace foo bar --all-tables-with-prefix`
    Then STDOUT should contain:
      """
      Success:
      """
    And the return code should be 0

    When I run `wp option update test_key "[\"foo\"]" --format=json --url=example.com`
    Then STDOUT should contain:
      """
      Success:
      """

    # Specific tables should permit search-replace
    When I run `wp search-replace foo bar wp_options`
    Then STDOUT should contain:
      """
      Success:
      """
    And the return code should be 0

  @skip-windows
  Scenario: Allow disabling ini_set()
    Given an empty directory
    When I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--ddisable_functions=ini_set} cli info`
    Then the return code should be 0

  # TODO: Make test work for Windows.
  @skip-windows
  Scenario: Test early root detection

    Given an empty directory
    And a include.php file:
    """
    <?php
      namespace WP_CLI\Bootstrap;

      // To override posix_geteuid in our namespace
    function posix_geteuid() {
        return 0;
    }
    """

    And I try `WP_CLI_EARLY_REQUIRE=include.php wp cli version --debug`

    Then STDERR should contain:
    """
    WP_CLI\Bootstrap\CheckRoot
    """

    And STDERR should not contain:
    """
    WP_CLI\Bootstrap\IncludeRequestsAutoloader
    """

    And STDERR should contain:
    """
    YIKES!
    """

  Scenario: Fallback autoloader runs before package autoloader and keeps higher priority
    Given an empty directory
    And a packages/vendor/autoload.php file:
      """
      <?php
      if ( ! class_exists( 'Composer\Autoload\ClassLoader', false ) ) {
          require WP_CLI_VENDOR_DIR . '/composer/ClassLoader.php';
      }

      $loader = new Composer\Autoload\ClassLoader();
      $loader->addClassMap(
          [
              'WP_CLI_Test_Pkg_Order_Marker' => __FILE__,
          ]
      );
      $loader->register( true );

      return $loader;
      """
    And a check-order.php file:
      """
      <?php
      /**
       * Verifies autoloader stack order: framework < fallback < packages.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'check-autoloader-order',
          static function () {
              $framework_pos = null;
              $fallback_pos  = null;
              $package_pos   = null;

              foreach ( spl_autoload_functions() ?: [] as $index => $loader ) {
                  if ( ! is_array( $loader ) ) {
                      continue;
                  }
                  if ( null === $framework_pos && $loader[0] instanceof \WP_CLI\Autoloader ) {
                      $framework_pos = $index;
                  }
                  if ( $loader[0] instanceof \Composer\Autoload\ClassLoader ) {
                      $classmap = $loader[0]->getClassMap();
                      if ( isset( $classmap['WP_CLI_Test_Pkg_Order_Marker'] ) ) {
                          $package_pos = $index;
                      } elseif ( null === $fallback_pos ) {
                          $fallback_pos = $index;
                      }
                  }
              }

              if ( 0 !== $framework_pos || null === $fallback_pos || null === $package_pos || ! ( $framework_pos < $fallback_pos && $fallback_pos < $package_pos ) ) {
                  WP_CLI::error( "Unexpected autoloader order: framework={$framework_pos}, fallback={$fallback_pos}, package={$package_pos}" );
              }

              WP_CLI::success( 'Autoloader order verified.' );
          }
      );
      """
    And a wp-cli.yml file:
      """
      env:
        WP_CLI_PACKAGES_DIR: ./packages
      """

    When I try `wp cli version --debug`
    Then STDERR should match /WP_CLI\\Bootstrap\\IncludeFallbackAutoloader[\s\S]*WP_CLI\\Bootstrap\\IncludePackageAutoloader/

    When I run `wp --require=check-order.php check-autoloader-order`
    Then STDOUT should contain:
      """
      Success: Autoloader order verified.
      """
    And STDERR should be empty

  Scenario: Protected commands skip WP root discovery and Requests autoloader from current directory
    Given an empty directory
    And an index.php file:
      """
      <?php
      file_put_contents( __DIR__ . '/executed_index.txt', '1' );
      require __DIR__ . '/wp-blog-header.php';
      """
    And a wp-includes/Requests/src/Autoload.php file:
      """
      <?php
      file_put_contents( __DIR__ . '/../../../executed_requests.txt', '1' );
      """

    When I run `wp cli info`
    Then the return code should be 0
    And the executed_index.txt file should not exist
    And the executed_requests.txt file should not exist

    When I run `wp package list`
    Then the return code should be 0
    And the executed_index.txt file should not exist
    And the executed_requests.txt file should not exist

  @skip-windows
  Scenario: Restart with OPcache's file cache when WP_CLI_OPCACHE is set
    Given an empty directory
    And a check-opcache.php file:
      """
      <?php
      $expected = getenv( 'WP_CLI_CACHE_DIR' ) . '/opcache';
      // Without OPcache, WP-CLI runs as usual. The restarted process removes its temporary ini file.
      if ( ! extension_loaded( 'Zend OPcache' ) || ( ini_get( 'opcache.enable_cli' ) && ini_get( 'opcache.file_cache' ) === $expected && ! file_exists( (string) php_ini_loaded_file() ) ) ) {
          echo "OPcache: ok\n";
      }
      echo 'STDIN: ', trim( (string) fgets( STDIN ) ), "\n";
      echo 'memory_limit: ', ini_get( 'memory_limit' ), "\n";
      exit( 3 );
      """
    # The tests may launch WP-CLI with a file cache of their own, which these settings turn off again.
    # WP-CLI doesn't restart while Xdebug is active, so that is turned off as well.
    And a wp-without-opcache file:
      """
      #!/bin/sh
      export XDEBUG_MODE=off WP_CLI_CACHE_DIR="$PWD/cache"
      wp="$(command -v wp)"
      php_args="-d opcache.enable_cli=0 -d opcache.file_cache= -d opcache.file_cache_only=0 $EXTRA_PHP_ARGS"

      # A Phar is run by PHP itself, which doesn't know about WP_CLI_PHP_ARGS.
      if [ "$(head -c 19 "$wp")" = "#!/usr/bin/env php" ]; then
          exec php $php_args "$wp" "$@"
      fi

      WP_CLI_PHP_ARGS="$php_args" exec wp "$@"
      """
    And I run `chmod +x wp-without-opcache`

    When I try `echo hello | WP_CLI_OPCACHE=1 EXTRA_PHP_ARGS='-d memory_limit=321M' ./wp-without-opcache eval-file check-opcache.php --skip-wordpress`
    Then STDOUT should be:
      """
      OPcache: ok
      STDIN: hello
      memory_limit: 321M
      """
    And STDERR should be empty
    And the return code should be 3

    # `wp cli info` shows the php.ini file, not the temporary ini file of the restarted process.
    When I run `./wp-without-opcache eval 'echo json_encode( php_ini_loaded_file() );' --skip-wordpress`
    Then save STDOUT as {PHP_INI}

    When I try `WP_CLI_OPCACHE=1 ./wp-without-opcache cli info --format=json`
    Then STDOUT should be JSON containing:
      """
      {"php_ini_used":{PHP_INI}}
      """
    And the return code should be 0

    # A file cache directory that other users can write to is not used.
    When I try `chmod 777 cache/opcache`
    And I run `WP_CLI_OPCACHE=1 ./wp-without-opcache eval 'echo ini_get( "opcache.file_cache" ) ? "file cache" : "no file cache";' --skip-wordpress`
    Then STDOUT should be:
      """
      no file cache
      """

    When I try `chmod 700 cache/opcache`
    And I run `./wp-without-opcache eval 'echo ini_get( "opcache.file_cache" ) ? "file cache" : "no file cache";' --skip-wordpress`
    Then STDOUT should be:
      """
      no file cache
      """

    # `false`, `off` and `no` turn it off.
    When I run `WP_CLI_OPCACHE=false ./wp-without-opcache eval 'echo ini_get( "opcache.file_cache" ) ? "file cache" : "no file cache";' --skip-wordpress`
    Then STDOUT should be:
      """
      no file cache
      """

    When I run `WP_CLI_OPCACHE=off ./wp-without-opcache eval 'echo ini_get( "opcache.file_cache" ) ? "file cache" : "no file cache";' --skip-wordpress`
    Then STDOUT should be:
      """
      no file cache
      """

    # A symlinked file cache directory is not used, even if its target is private.
    When I run `mv cache/opcache private-opcache && ln -s ../private-opcache cache/opcache`
    And I run `WP_CLI_OPCACHE=1 ./wp-without-opcache eval 'echo ini_get( "opcache.file_cache" ) ? "file cache" : "no file cache";' --skip-wordpress`
    Then STDOUT should be:
      """
      no file cache
      """

    When I run `rm cache/opcache && mv private-opcache cache/opcache`
    And I run `WP_CLI_OPCACHE=1 EXTRA_PHP_ARGS='-d opcache.save_comments=0 -d opcache.validate_timestamps=0' ./wp-without-opcache eval 'echo ( ! extension_loaded( "Zend OPcache" ) || ( ini_get( "opcache.save_comments" ) && ini_get( "opcache.validate_timestamps" ) ) ) ? "ok" : "not ok";' --skip-wordpress`
    Then STDOUT should be:
      """
      ok
      """

    When I run `WP_CLI_OPCACHE=1 EXTRA_PHP_ARGS='-d opcache.enable=0' ./wp-without-opcache eval 'echo ini_get( "opcache.file_cache" ) ? "file cache" : "no file cache";' --skip-wordpress`
    Then STDOUT should be:
      """
      no file cache
      """

    Given a wp-cli.yml file:
      """
      env:
        WP_CLI_OPCACHE: 1
      """

    When I try `echo hello | ./wp-without-opcache eval-file check-opcache.php --skip-wordpress`
    Then STDOUT should contain:
      """
      OPcache: ok
      """
    And the return code should be 3

  @skip-windows @require-extension-pcntl
  Scenario: OPcache restart forwards termination signals and reports signal exit codes
    Given an empty directory
    And a wait.php file:
      """
      <?php
      file_put_contents( 'opcache.flag', extension_loaded( 'Zend OPcache' ) ? '1' : '0' );
      file_put_contents( 'child.pid.tmp', (string) getmypid() );
      rename( 'child.pid.tmp', 'child.pid' );
      for ( $i = 0; $i < 200; $i++ ) {
          usleep( 50000 );
      }
      exit( 99 );
      """
    And a wp-without-opcache file:
      """
      #!/bin/sh
      export XDEBUG_MODE=off WP_CLI_CACHE_DIR="$PWD/cache"
      wp="$(command -v wp)"
      php_args="-d opcache.enable_cli=0 -d opcache.file_cache= -d opcache.file_cache_only=0 $EXTRA_PHP_ARGS"

      # A Phar is run by PHP itself, which doesn't know about WP_CLI_PHP_ARGS.
      if [ "$(head -c 19 "$wp")" = "#!/usr/bin/env php" ]; then
          exec php $php_args "$wp" "$@"
      fi

      WP_CLI_PHP_ARGS="$php_args" exec wp "$@"
      """
    And a test-signal.sh file:
      """
      #!/bin/sh
      target="$1"
      sig="$2"
      rm -f child.pid child.pid.tmp opcache.flag

      WP_CLI_OPCACHE=1 ./wp-without-opcache eval-file wait.php --skip-wordpress &
      parent=$!

      i=0
      while [ ! -s child.pid ] && [ "$i" -lt 200 ]; do
          php -n -r 'usleep( 20000 );'
          i=$((i + 1))
      done

      if [ ! -s child.pid ]; then
          kill -KILL "$parent" 2>/dev/null
          wait "$parent" 2>/dev/null
          echo "timed out waiting for child"
          exit 1
      fi

      child=$(cat child.pid)
      if [ "$(cat opcache.flag)" = "1" ] && [ "$child" = "$parent" ]; then
          kill -KILL "$parent" 2>/dev/null
          wait "$parent" 2>/dev/null
          echo "did not restart"
          exit 1
      fi

      if [ "$target" = "parent" ]; then
          kill -"$sig" "$parent"
      else
          kill -"$sig" "$child"
      fi

      wait "$parent" 2>/dev/null
      code=$?

      if kill -0 "$child" 2>/dev/null; then
          kill -KILL "$child" 2>/dev/null
          echo "exit=$code child=running"
          exit 1
      fi

      echo "exit=$code child=stopped"
      """
    And I run `chmod +x test-signal.sh wp-without-opcache`

    When I run `./test-signal.sh parent TERM`
    Then STDOUT should be:
      """
      exit=143 child=stopped
      """

    When I run `./test-signal.sh parent HUP`
    Then STDOUT should be:
      """
      exit=129 child=stopped
      """

    When I run `./test-signal.sh child KILL`
    Then STDOUT should be:
      """
      exit=137 child=stopped
      """

  Scenario: Commands that do not load WordPress do not execute Requests autoloaders from the working directory
    Given an empty directory
    And a wp-load.php file:
      """
      <?php
      """
    And a wp-includes/version.php file:
      """
      <?php
      $wp_version = '6.7';
      """
    And a wp-includes/Requests/src/Autoload.php file:
      """
      <?php
      file_put_contents( __DIR__ . '/../../../executed_requests_v2.txt', '1' );
      """
    And a wp-includes/class-requests.php file:
      """
      <?php
      file_put_contents( __DIR__ . '/../executed_requests_v1.txt', '1' );
      """

    When I run `wp cli version`
    Then the return code should be 0
    And the executed_requests_v2.txt file should not exist
    And the executed_requests_v1.txt file should not exist

    When I run `wp eval "echo WP_CLI\RequestsLibrary::is_cli() && class_exists( '\WpOrg\Requests\Requests' ) ? 'bundled' : 'unexpected';" --skip-wordpress`
    Then STDOUT should be:
      """
      bundled
      """
    And the executed_requests_v2.txt file should not exist
    And the executed_requests_v1.txt file should not exist

    When I try `wp plugin list`
    Then the return code should be 1
    And STDERR should contain:
      """
      'wp-config.php' not found.
      """
    And the executed_requests_v2.txt file should not exist
    And the executed_requests_v1.txt file should not exist

    When I try `wp eval "echo 'should not run';"`
    Then the return code should be 1
    And STDERR should contain:
      """
      'wp-config.php' not found.
      """
    And the executed_requests_v2.txt file should not exist
    And the executed_requests_v1.txt file should not exist

    When I try `wp --http=http://example.com option get home`
    Then the return code should be 1
    And the executed_requests_v2.txt file should not exist
    And the executed_requests_v1.txt file should not exist

    When I try `wp nonexistent-command`
    Then the return code should be 1
    And the executed_requests_v2.txt file should not exist
    And the executed_requests_v1.txt file should not exist
