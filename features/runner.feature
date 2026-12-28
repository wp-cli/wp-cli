Feature: Runner WP-CLI

  Scenario: Path argument should be slashed correctly
    When I try `wp no-such-command --path=/foo --debug`
    Then STDERR should contain:
      """
      ABSPATH defined: /foo/
      """

    When I try `wp no-such-command --path=/foo/ --debug`
    Then STDERR should contain:
      """
      ABSPATH defined: /foo/
      """

    When I try `wp no-such-command --path=/foo\\ --debug`
    Then STDERR should contain:
      """
      ABSPATH defined: /foo/
      """

  Scenario: ABSPATH can be defined outside of WP-CLI
    Given an empty directory
    And a wp-cli.yml file:
      """
      require:
        - abspath.php
      """
    And a abspath.php file:
      """
      <?php
      if ( ! defined( 'ABSPATH' ) ) {
          define( 'ABSPATH', '/some_path/' );
      }
      """

    When I try `wp no-such-command --debug`
    Then STDERR should not contain:
      """
      Constant ABSPATH already defined in
      """
    And STDERR should contain:
      """
      ABSPATH defined: /some_path/
      """

    When I try `wp no-such-command --path=/foo --debug`
    Then STDERR should contain:
      """
      The --path parameter cannot be used when ABSPATH is already defined elsewhere
      """

  Scenario: Empty path argument should be handled correctly
    When I try `wp no-such-command --path`
    Then STDERR should contain:
      """
      The --path parameter cannot be empty when provided
      """

    When I try `wp no-such-command --path=`
    Then STDERR should contain:
      """
      The --path parameter cannot be empty when provided
      """

    When I try `wp no-such-command --path= some_path`
    Then STDERR should contain:
      """
      The --path parameter cannot be empty when provided
      """

  Scenario: Suggest 'meta' when 'option' subcommand is run
    Given a WP install
    And a session_no file:
      """
      n
      """
    And a session_yes file:
      """
      y
      """

    When I try `WP_CLI_AUTOCORRECT=confirm wp network option < session_no`
    Then STDERR should contain:
      """
      Warning: 'option' is not a registered subcommand of 'network'. See 'wp help network' for available subcommands.
      """
    And STDOUT should contain:
      """
      Did you mean 'meta'? [y/n]
      """
    And the return code should be 0

    When I try `WP_CLI_AUTOCORRECT=confirm wp network option < session_yes`
    Then STDERR should contain:
      """
      Warning: 'option' is not a registered subcommand of 'network'. See 'wp help network' for available subcommands.
      """
    And STDOUT should contain:
      """
      Did you mean 'meta'? [y/n]
      """
    And STDOUT should contain:
      """
      See 'wp help network meta <command>' for more information
      """
    And the return code should be 0

  Scenario: Suggest 'wp term <command>' when an invalid taxonomy command is run
    Given a WP install

    When I try `wp category list`
    Then STDERR should contain:
      """
      Did you mean 'wp term <command>'?
      """
    And the return code should be 1

  Scenario: Suggest 'wp post <command>' when an invalid post type command is run
    Given a WP install

    When I try `wp page create`
    Then STDERR should contain:
      """
      Did you mean 'wp post --post_type=page <command>'?
      """
    And the return code should be 1

  Scenario: Uncaught exceptions should be transformed to WP-CLI errors
    Given an empty directory
    And a test-exception.php file:
      """
      <?php
      /**
       * Test command that throws various exceptions
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'test-exception',
          function () {
              throw new \Exception( 'Test exception message' );
          },
          array( 'when' => 'before_wp_load' )
      );

      WP_CLI::add_command(
          'test-runtime-exception',
          function () {
              throw new \RuntimeException( 'Test runtime exception message' );
          },
          array( 'when' => 'before_wp_load' )
      );
      """

    When I try `wp --require=test-exception.php test-exception`
    Then STDERR should contain:
      """
      Error: Exception: Test exception message
      """
    And the return code should be 1

    When I try `wp --require=test-exception.php test-runtime-exception`
    Then STDERR should contain:
      """
      Error: RuntimeException: Test runtime exception message
      """
    And the return code should be 1

    When I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--dlog_errors=1 -derror_log={RUN_DIR}/php-errors.log} --require=test-exception.php test-runtime-exception`
    Then STDERR should contain:
      """
      Error: RuntimeException: Test runtime exception message
      """
    And the return code should be 1
    And the php-errors.log file should contain:
      """
      PHP Fatal error:  Uncaught RuntimeException: Test runtime exception message in
      """

  Scenario: Path argument with single-dot segment should produce canonical ABSPATH
    When I try `wp no-such-command --path=/foo/./bar --debug`
    Then STDERR should contain:
      """
      ABSPATH defined: /foo/bar/
      """

    When I try `wp no-such-command --path=/foo/./bar/ --debug`
    Then STDERR should contain:
      """
      ABSPATH defined: /foo/bar/
      """

    Given an empty directory
    And a wp-cli.yml file:
      """
      path: ./public/wp
      """

    When I try `wp no-such-command --debug`
    Then STDERR should not match /ABSPATH defined: .*\/\.\//

  @skip-windows
  Scenario: Non-docker-compose SSH schemes do not probe docker compose
    Given an empty directory
    And a bin/docker file:
      """
      #!/bin/sh
      touch "$PWD/docker-probed"
      exit 0
      """
    And a check-ssh.php file:
      """
      <?php
      $runner = WP_CLI::get_runner();
      $method = new ReflectionMethod( $runner, 'generate_ssh_command' );
      if ( PHP_VERSION_ID < 80100 ) {
          $method->setAccessible( true );
      }
      foreach ( array( null, 'ssh', 'vagrant', 'docker' ) as $scheme ) {
          $bits = array( 'host' => 'example.com' );
          if ( null !== $scheme ) {
              $bits['scheme'] = $scheme;
          }
          $method->invoke( $runner, $bits, 'wp cli version' );
      }
      echo file_exists( getcwd() . '/docker-probed' ) ? "PROBED\n" : "SKIPPED\n";
      """

    When I run `chmod +x bin/docker && PATH="$PWD/bin:$PATH" wp eval-file check-ssh.php --skip-wordpress`
    Then STDOUT should be:
      """
      SKIPPED
      """
    And STDERR should be empty

  Scenario: Looking for the WordPress root should not trigger open_basedir warnings
    Given an empty directory
    And an empty site/current directory

    When I try `wp eval "ini_set( 'open_basedir', dirname( getcwd() ) . PATH_SEPARATOR . WP_CLI_ROOT ); echo WP_CLI::get_runner()->find_wp_root();" --skip-wordpress` from 'site/current'
    Then STDERR should be empty
    And STDOUT should contain:
      """
      current
      """

  Scenario: Enforce minimum supported WordPress version
    Given an empty directory
    And a wp-load.php file:
      """
      <?php
      """
    And a wp-includes/version.php file:
      """
      <?php
      $wp_version = '4.8.25';
      """

    When I try `wp plugin list`
    Then STDERR should be:
      """
      Error: WP-CLI needs WordPress 4.9 or later to work properly. The version currently installed is 4.8.25.
      Try running `wp core download --force`.
      """
    And the return code should be 1

    Given a wp-includes/version.php file:
      """
      <?php
      $wp_version = '4.9';
      """

    When I try `wp plugin list`
    Then STDERR should contain:
      """
      'wp-config.php' not found.
      """
    And STDERR should not contain:
      """
      WP-CLI needs WordPress
      """
    And the return code should be 1
