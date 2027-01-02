Feature: Various utilities for WP-CLI commands

  @skip-windows
  Scenario Outline: Check that `proc_open()` and `proc_close()` aren't disabled for `WP_CLI::launch()`
    When I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--ddisable_functions=<func>} --skip-wordpress eval "WP_CLI::launch( null );"`
    Then STDERR should contain:
      """
      Error: Cannot do 'launch': The PHP functions `proc_open()` and/or `proc_close()` are disabled
      """
    And STDOUT should be empty
    And the return code should be 1

    Examples:
      | func       |
      | proc_open  |
      | proc_close |

  @skip-windows
  Scenario: Escape the script path when launching subprocesses
    Given an empty directory
    And a wp-cli-bootstrap.php file:
      """
      <?php
      define( 'WP_CLI_ROOT', '{FRAMEWORK_ROOT}' );
      require_once WP_CLI_ROOT . '/php/wp-cli.php';
      """
    And a launch-subprocesses.php file:
      """
      <?php
      $launch_self_exit_code = WP_CLI::launch_self( 'cli', [ 'version' ], [], false );
      $runcommand_exit_code  = WP_CLI::runcommand(
          'cli version',
          [
              'launch'     => true,
              'exit_error' => false,
              'return'     => 'return_code',
          ]
      );

      WP_CLI::log( "{$launch_self_exit_code},{$runcommand_exit_code}" );
      """

    When I run `cp wp-cli-bootstrap.php "wp cli"`
    And I run `php "wp cli" --skip-wordpress eval-file launch-subprocesses.php`
    Then STDOUT should be:
      """
      0,0
      """
    And STDERR should be empty
    And the return code should be 0

  Scenario: HTTP URL scheme clears pre-existing HTTPS server variable
    Given an empty directory
    And a test.php file:
      """
      <?php
      $_SERVER['HTTPS'] = 'on';
      WP_CLI::set_url( 'http://example.com' );
      echo isset( $_SERVER['HTTPS'] ) ? 'set' : 'not set';
      """

    When I run `wp --skip-wordpress eval-file test.php`
    Then STDOUT should be:
      """
      not set
      """

  Scenario: HTTPS URL scheme sets HTTPS server variable
    Given an empty directory
    And a test.php file:
      """
      <?php
      WP_CLI::set_url( 'https://example.com' );
      echo isset( $_SERVER['HTTPS'] ) && $_SERVER['HTTPS'] === 'on' ? 'on' : 'off';
      """

    When I run `wp --skip-wordpress eval-file test.php`
    Then STDOUT should be:
      """
      on
      """

  Scenario: Register commands with Class::method string callables and static methods on non-instantiable classes
    Given an empty directory
    And a static-command.php file:
      """
      <?php
      abstract class Abstract_Static_Command {
          /**
           * Echoes a greeting.
           *
           * @when before_wp_load
           */
          public static function greet( $args ) {
              WP_CLI::line( 'hello ' . ( $args[0] ?? 'world' ) );
          }
      }

      WP_CLI::add_command( 'static-str', 'Abstract_Static_Command::greet' );
      WP_CLI::add_command( 'static-arr', [ 'Abstract_Static_Command', 'greet' ] );
      """

    When I run `wp --require=static-command.php static-str string`
    Then STDOUT should be:
      """
      hello string
      """
    And STDERR should be empty

    When I run `wp --require=static-command.php static-arr array`
    Then STDOUT should be:
      """
      hello array
      """
    And STDERR should be empty

  Scenario: WP_CLI::confirm() fails on non-interactive EOF and can be skipped with --yes
    Given an empty directory
    And I run `php -r "file_put_contents( 'empty_stdin', '' );"`
    And a confirm-command.php file:
      """
      <?php
      /**
       * Confirms before continuing.
       *
       * ## OPTIONS
       *
       * [--yes]
       * : Skip confirmation.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'confirm-test',
          function ( $args, $assoc_args ) {
              WP_CLI::confirm( 'Proceed?', $assoc_args );
              WP_CLI::success( 'Continued.' );
          }
      );
      """

    When I try `wp --require=confirm-command.php confirm-test < empty_stdin`
    Then STDERR should contain:
      """
      Error: Proceed? Pass --yes to skip confirmation in non-interactive mode.
      """
    And STDOUT should be empty
    And the return code should be 1

    When I run `wp --require=confirm-command.php confirm-test --yes < empty_stdin`
    Then STDOUT should be:
      """
      Success: Continued.
      """
    And STDERR should be empty
    And the return code should be 0

  @skip-windows
  Scenario: WP_CLI::confirm() accepts buffered piped answers and fails on a closed empty pipe
    Given an empty directory
    And a confirm-twice-command.php file:
      """
      <?php
      WP_CLI::add_command(
          'confirm-twice',
          function ( $args, $assoc_args ) {
              WP_CLI::confirm( 'First?', $assoc_args );
              WP_CLI::confirm( 'Second?', $assoc_args );
              WP_CLI::success( 'Continued twice.' );
          },
          [ 'when' => 'before_wp_load' ]
      );
      """

    When I run `(printf 'y\ny\n'; sleep 1) | wp --require=confirm-twice-command.php confirm-twice`
    Then STDOUT should contain:
      """
      Success: Continued twice.
      """
    And STDERR should be empty
    And the return code should be 0

    When I try `true | wp --require=confirm-twice-command.php confirm-twice`
    Then STDERR should contain:
      """
      Error: First? Pass --yes to skip confirmation in non-interactive mode.
      """
    And the return code should be 1

  @skip-windows @skip-macos
  Scenario: WP_CLI::confirm() reads terminal STDIN when STDOUT is redirected
    Given an empty directory
    And a confirm-command.php file:
      """
      <?php
      WP_CLI::add_command(
          'confirm-test',
          function ( $args, $assoc_args ) {
              WP_CLI::confirm( 'Proceed?', $assoc_args );
              WP_CLI::success( 'Continued.' );
          },
          [ 'when' => 'before_wp_load' ]
      );
      """

    When I run `printf 'y\n' | script -qec "wp --require=confirm-command.php confirm-test > confirm-output.txt" /dev/null`
    Then the return code should be 0

    When I run `cat confirm-output.txt`
    Then STDOUT should contain:
      """
      Success: Continued.
      """
