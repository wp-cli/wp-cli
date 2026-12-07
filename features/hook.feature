Feature: Tests `WP_CLI::add_hook()`

  Scenario: Add callback to the `before_invoke:plugin list`
    Given a WP installation
    And a before-invoke.php file:
      """
      <?php
      $callback = function () {
          WP_CLI::log( '`add_hook()` to the `before_invoke` is working.' );
      };

      WP_CLI::add_hook( 'before_invoke:plugin list', $callback );
      """
    And a wp-cli.yml file:
      """
      require:
        - before-invoke.php
      """

    When I run `wp plugin list`
    Then STDOUT should contain:
      """
      `add_hook()` to the `before_invoke` is working.
      """
    And the return code should be 0

  # `wp db check` does not yet work on SQLite,
  # See https://github.com/wp-cli/db-command/issues/234
  @require-mysql
  Scenario: Add callback to the `before_invoke:db check`
    Given a WP installation
    And a before-invoke.php file:
      """
      <?php
      $callback = function () {
          WP_CLI::log( '`add_hook()` to the `before_invoke` is working.' );
      };

      WP_CLI::add_hook( 'before_invoke:db check', $callback );
      """
    And a wp-cli.yml file:
      """
      require:
        - before-invoke.php
      """

    When I run `wp db check`
    Then STDOUT should contain:
      """
      `add_hook()` to the `before_invoke` is working.
      """
    And the return code should be 0

  Scenario: Add callback to the `before_invoke:core version`
    Given a WP installation
    And a before-invoke.php file:
      """
      <?php
      $callback = function () {
          WP_CLI::log( '`add_hook()` to the `before_invoke` is working.' );
      };

      WP_CLI::add_hook( 'before_invoke:core version', $callback );
      """
    And a wp-cli.yml file:
      """
      require:
        - before-invoke.php
      """

    When I run `wp core version`
    Then STDOUT should contain:
      """
      `add_hook()` to the `before_invoke` is working.
      """
    And the return code should be 0

  Scenario: Add callback to the `before_run_command` with args
    Given a WP installation
    And a before-run-command.php file:
      """
      <?php
      $callback = function ( $args, $assoc_args, $options ) {
          WP_CLI::log( '`add_hook()` to the `before_run_command` is working.' );
          if ( 'version' !== $args[1] ) {
              WP_CLI::error( 'Arg context not being passed in to callback properly' );
          }

          if ( ! array_key_exists( 'extra', $assoc_args ) ) {
              WP_CLI::error( 'Assoc arg context not being passed in to callback properly' );
          }
      };

      WP_CLI::add_hook( 'before_run_command', $callback );
      """
    And a wp-cli.yml file:
      """
      require:
        - before-run-command.php
      """

    When I run `wp core version --extra`
    Then STDOUT should contain:
      """
      `add_hook()` to the `before_run_command` is working.
      """
    And the return code should be 0

  Scenario: Use return value of a callback hook
    Given a WP installation
    And a custom-hook.php file:
      """
      <?php
      $callback = function ( $first, $second ) {
          WP_CLI::log( '`add_hook()` to the `custom_hook` is working.' );
          if ( 'value1' !== $first ) {
              WP_CLI::error( 'First argument is not being passed in to callback properly' );
          }

          if ( 'value2' !== $second ) {
              WP_CLI::error( 'Second argument is not being passed in to callback properly' );
          }

          return 'value3';
      };

      WP_CLI::add_hook( 'custom_hook', $callback );

      $result = WP_CLI::do_hook( 'custom_hook', 'value1', 'value2' );

      if ( empty( $result ) ) {
          WP_CLI::error( 'First argument is not returned via do_hook()' );
      }

      if ( 'value3' !== $result ) {
          WP_CLI::error( 'First argument is not mutable via do_hook()' );
      }
      """
    And a wp-cli.yml file:
      """
      require:
        - custom-hook.php
      """

    When I run `wp cli version`
    Then STDOUT should contain:
      """
      `add_hook()` to the `custom_hook` is working.
      """
    And STDOUT should not contain:
      """
      First argument is not being passed in to callback properly
      """
    And STDOUT should not contain:
      """
      Second argument is not being passed in to callback properly
      """
    And STDOUT should not contain:
      """
      First argument is not returned via do_hook()
      """
    And STDOUT should not contain:
      """
      First argument is not mutable via do_hook()
      """
    And the return code should be 0

  Scenario: Callback hook with arguments does not break on bad callback
    Given a WP installation
    And a custom-hook.php file:
      """
      <?php
      $callback = function ( $first, $second ) {
          WP_CLI::log( '`add_hook()` to the `custom_hook` is working.' );
          if ( 'value1' !== $first ) {
              WP_CLI::error( 'First argument is not being passed in to callback properly' );
          }

          if ( 'value2' !== $second ) {
              WP_CLI::error( 'Second argument is not being passed in to callback properly' );
          }
      };

      WP_CLI::add_hook( 'custom_hook', $callback );

      $result = WP_CLI::do_hook( 'custom_hook', 'value1', 'value2' );

      if ( empty( $result ) ) {
          WP_CLI::error( 'First argument is not returned via do_hook()' );
      }

      if ( 'value1' !== $result ) {
          WP_CLI::error( 'First argument is not correctly returned on bad callback missing return' );
      }
      """
    And a wp-cli.yml file:
      """
      require:
        - custom-hook.php
      """

    When I run `wp cli version`
    Then STDOUT should contain:
      """
      `add_hook()` to the `custom_hook` is working.
      """
    And STDOUT should not contain:
      """
      First argument is not being passed in to callback properly
      """
    And STDOUT should not contain:
      """
      Second argument is not being passed in to callback properly
      """
    And STDOUT should not contain:
      """
      First argument is not returned via do_hook()
      """
    And STDOUT should not contain:
      """
      First argument is not correctly returned on bad callback missing return
      """
    And the return code should be 0

  Scenario: Register a command only when `find_command_to_run_pre` looks it up
    Given an empty directory
    And a register-on-demand.php file:
      """
      <?php
      // A callback written before the hook passed arguments, which returns a value.
      WP_CLI::add_hook(
          'find_command_to_run_pre',
          function () {
              return true;
          }
      );

      // A callback that changes its arguments through a by-reference parameter.
      WP_CLI::add_hook(
          'find_command_to_run_pre',
          function ( &$args ) {
              $args = [];
          }
      );

      WP_CLI::add_hook(
          'find_command_to_run_pre',
          function ( $args ) {
              static $registered = false;
              if ( $registered || ! in_array( 'on-demand', $args, true ) ) {
                  return;
              }
              $registered = true;
              WP_CLI::warning( 'Registering on-demand.' );
              WP_CLI::add_command(
                  'on-demand',
                  function () {
                      WP_CLI::success( 'On demand.' );
                  },
                  [
                      'shortdesc' => 'Runs on demand.',
                      'when'      => 'before_wp_load',
                  ]
              );
          }
      );
      """

    When I run `wp --require=register-on-demand.php cli version`
    Then STDERR should be empty

    When I try `wp --require=register-on-demand.php on-demand`
    Then STDOUT should be:
      """
      Success: On demand.
      """
    And STDERR should be:
      """
      Warning: Registering on-demand.
      """
    And the return code should be 0

    When I try `wp --require=register-on-demand.php help on-demand`
    Then STDOUT should contain:
      """
      Runs on demand.
      """
    And the return code should be 0

  Scenario: Deferred subcommand runs before_invoke and after_invoke hooks only once
    Given an empty directory
    And a deferred-hooks.php file:
      """
      <?php
      WP_CLI::add_command(
          'deferred-parent sub',
          function () {
              WP_CLI::line( 'MAIN' );
          },
          [
              'when'          => 'before_wp_load',
              'before_invoke' => function () {
                  WP_CLI::line( 'BEFORE' );
              },
              'after_invoke'  => function () {
                  WP_CLI::line( 'AFTER' );
              },
          ]
      );
      """

    When I run `wp --require=deferred-hooks.php deferred-parent sub`
    Then STDOUT should be:
      """
      BEFORE
      MAIN
      AFTER
      """
    And STDERR should be empty

  Scenario: Late parent registration preserves --require deferred sibling subcommands and single hooks
    Given an empty directory
    And a deferred-child.php file:
      """
      <?php
      WP_CLI::add_command(
          'late-parent sub',
          function () {
              WP_CLI::line( 'DEFERRED_CHILD' );
          },
          [
              'when'          => 'before_wp_load',
              'before_invoke' => function () {
                  WP_CLI::line( 'BEFORE' );
              },
              'after_invoke'  => function () {
                  WP_CLI::line( 'AFTER' );
              },
          ]
      );

      WP_CLI::add_command(
          'late-parent second',
          function () {
              WP_CLI::line( 'DEFERRED_SECOND' );
          },
          [
              'when'          => 'before_wp_load',
              'before_invoke' => function () {
                  WP_CLI::line( 'BEFORE_SECOND' );
              },
              'after_invoke'  => function () {
                  WP_CLI::line( 'AFTER_SECOND' );
              },
          ]
      );

      // Register the parent class after bootstrap's RegisterDeferredCommands has already run.
      WP_CLI::add_hook(
          'before_run_command',
          function () {
              static $added = false;
              if ( $added ) {
                  return;
              }
              $added = true;
              class Late_Parent_Command {
                  public function sub() {
                      WP_CLI::line( 'PARENT_METHOD' );
                  }

                  public function second() {
                      WP_CLI::line( 'PARENT_SECOND' );
                  }
              }
              WP_CLI::add_command( 'late-parent', 'Late_Parent_Command', [ 'when' => 'before_wp_load' ] );
          }
      );
      """

    When I run `wp --require=deferred-child.php late-parent sub`
    Then STDOUT should be:
      """
      BEFORE
      DEFERRED_CHILD
      AFTER
      """
    And STDERR should be empty

    When I run `wp --require=deferred-child.php late-parent second`
    Then STDOUT should be:
      """
      BEFORE_SECOND
      DEFERRED_SECOND
      AFTER_SECOND
      """
    And STDERR should be empty
