Feature: Ask for confirmation

  Background:
    Given an empty directory
    And a confirm-cmd.php file:
      """
      <?php
      /**
       * Does something destructive.
       *
       * ## OPTIONS
       *
       * [--yes]
       * : Answer yes to the confirmation message.
       *
       * @when before_wp_load
       */
      $destroy = function ( $args, $assoc_args ) {
          WP_CLI::confirm( 'Proceed?', $assoc_args );
          WP_CLI::success( 'Destroyed.' );
      };
      WP_CLI::add_command( 'destroy', $destroy );

      WP_CLI::add_command(
          'destroy-without-yes',
          function () {
              WP_CLI::confirm( 'Proceed?' );
              WP_CLI::success( 'Destroyed.' );
          },
          [ 'when' => 'before_wp_load' ]
      );

      WP_CLI::add_command(
          'destroy-twice',
          function () {
              WP_CLI::confirm( 'Proceed?' );
              WP_CLI::confirm( 'Really?' );
              WP_CLI::success( 'Destroyed.' );
          },
          [ 'when' => 'before_wp_load' ]
      );
      """
    And a wp-cli.yml file:
      """
      require:
        - confirm-cmd.php
      """

  Scenario: Answering the prompt through STDIN
    When I run `echo y | wp destroy`
    Then STDOUT should be:
      """
      Proceed? [y/n] Success: Destroyed.
      """

    When I run `echo n | wp destroy`
    Then STDOUT should contain:
      """
      Proceed? [y/n]
      """
    And STDOUT should not contain:
      """
      Destroyed
      """
    And the return code should be 0

    When I run `wp destroy --yes < /dev/null`
    Then STDOUT should be:
      """
      Success: Destroyed.
      """

  Scenario: Fail when STDIN ends before there is an answer
    When I try `wp destroy < /dev/null`
    Then STDOUT should contain:
      """
      Proceed? [y/n]
      """
    And STDOUT should not contain:
      """
      Destroyed
      """
    And STDERR should be:
      """
      Error: No response to the confirmation prompt, so the operation was not performed. Pass --yes to skip the prompt.
      """
    And the return code should be 1

    When I try `wp destroy-without-yes < /dev/null`
    Then STDERR should be:
      """
      Error: No response to the confirmation prompt, so the operation was not performed.
      """
    And the return code should be 1

  # Waiting for input on a pipe with a timeout is not supported on Windows.
  @skip-windows
  Scenario: Fail instead of blocking when STDIN is an open pipe without any input
    # The answer comes too late, which tells the timeout apart from STDIN ending.
    When I try `( sleep 3; echo y ) | WP_CLI_TEST_CONFIRM_TIMEOUT=1 wp destroy`
    Then STDERR should contain:
      """
      Error: No response to the confirmation prompt
      """
    And the return code should be 1

    When I run `( sleep 1; echo y ) | wp destroy`
    Then STDOUT should contain:
      """
      Success: Destroyed.
      """

    # Both answers arrive at once, while the pipe stays open.
    When I run `( printf 'y\ny\n'; sleep 3 ) | WP_CLI_TEST_CONFIRM_TIMEOUT=1 wp destroy-twice`
    Then STDOUT should contain:
      """
      Success: Destroyed.
      """
