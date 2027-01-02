Feature: `wp cli` tasks

  @less-than-php-8
  Scenario: Ability to detect a WP-CLI registered command
    Given a WP installation

    # Allow for composer/ca-bundle using `openssl_x509_parse()` which throws PHP warnings on old versions of PHP.
    When I try `wp package install wp-cli/scaffold-package-command`
    And I run `wp cli has-command scaffold package`
    Then the return code should be 0

    # Allow for composer/ca-bundle using `openssl_x509_parse()` which throws PHP warnings on old versions of PHP.
    When I try `wp package uninstall wp-cli/scaffold-package-command`
    And I try `wp cli has-command scaffold package`
    Then the return code should be 1

  Scenario: Ability to detect a command which is registered by plugin
    Given a WP installation
    And a wp-content/mu-plugins/test-cli.php file:
      """
      <?php
      // Plugin Name: Test CLI Help

      class TestCommand {
      }

      WP_CLI::add_command( 'test-command', 'TestCommand' );
      """

    When I run `wp cli has-command test-command`
    Then the return code should be 0

  Scenario: Dump the list of global parameters with values
    Given a WP installation

    When I run `wp cli param-dump --with-values | grep -o '"current":' | uniq -c | tr -d ' '`
    Then STDOUT should be:
      """
      24"current":
      """
    And STDERR should be empty
    And the return code should be 0

  Scenario: Dump the list of global parameters in plaintext format
    Given a WP installation

    # `plaintext` is an accepted alias of `var_export` for this command (see #4774),
    # so it must emit the var_export representation, not JSON.
    When I run `wp cli param-dump --format=plaintext`
    Then STDOUT should contain:
      """
      'path' =>
      """
    And STDERR should be empty
    And the return code should be 0

  Scenario: Checking whether a global configuration parameter exists or not
    Given a WP installation
    And a custom-cmd.php file:
      """
      <?php
      class Custom_Command extends WP_CLI_Command {

          /**
           * Custom command to validate a global configuration does exist or not.
           *
           * <config>
           * : Configuration parameter name to check for.
           *
           * @when after_wp_load
           */
          public function __invoke( $args ) {
              if ( WP_CLI::has_config( $args[0] ) ) {
                  WP_CLI::log( "Global configuration '{$args[0]}' does exist." );
              } else {
                  WP_CLI::log( "Global configuration '{$args[0]}' does not exist." );
              }
          }
      }
      WP_CLI::add_command( 'custom-command', 'Custom_Command' );
      """

    When I run `wp --require=custom-cmd.php custom-command url`
    Then STDOUT should be:
      """
      Global configuration 'url' does exist.
      """

    When I run `wp --require=custom-cmd.php custom-command dummy`
    Then STDOUT should be:
      """
      Global configuration 'dummy' does not exist.
      """

  Scenario: Dump command list with alias included
    Given a WP installation
    And a custom-cmd-with-alias.php file:
      """
      <?php
      class Custom_Alias_Command extends WP_CLI_Command {

          /**
           * Custom command with an alias.
           *
           * @alias custom-alias
           * @when after_wp_load
           */
          public function __invoke( $args ) {
              WP_CLI::success( 'Command executed.' );
          }
      }
      WP_CLI::add_command( 'custom-command-with-alias', 'Custom_Alias_Command' );
      """

    When I run `wp --require=custom-cmd-with-alias.php cli cmd-dump`
    Then STDOUT should contain:
      """
      "name":"custom-command-with-alias"
      """
    And STDOUT should contain:
      """
      "alias":"custom-alias"
      """
    And STDOUT should contain:
      """
      "longdesc":
      """

    When I run `wp --require=custom-cmd-with-alias.php cli cmd-dump custom-command-with-alias --skip-longdesc`
    Then STDOUT should contain:
      """
      "name":"custom-command-with-alias"
      """
    And STDOUT should not contain:
      """
      "longdesc":
      """
    And STDOUT should not contain:
      """
      "name":"help"
      """

    When I try `wp cli cmd-dump nonexistent-command`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'nonexistent-command' is not a registered wp command.
      """

    When I try `wp cli cmd-dump cli version extra-arg`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'extra-arg' is not a registered subcommand of 'wp cli version'.
      """

    Given a wp-content/mu-plugins/mu-cmd.php file:
      """
      <?php
      if ( defined( 'WP_CLI' ) && WP_CLI ) {
          WP_CLI::add_command(
              'mu-dump-test',
              function () {
                  WP_CLI::success( 'ok' );
              }
          );
      }
      """

    When I run `wp cli cmd-dump --skip-longdesc`
    Then STDOUT should not contain:
      """
      "name":"mu-dump-test"
      """

    When I run `wp cli cmd-dump mu-dump-test --load-wordpress --skip-longdesc`
    Then STDOUT should contain:
      """
      "name":"mu-dump-test"
      """

    When I try `wp cli cmd-dump --load-wordpress --path=nonexistent-dir`
    Then the return code should be 1
    And STDERR should contain:
      """
      This does not seem to be a WordPress installation.
      """
