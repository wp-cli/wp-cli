Feature: Run a WP-CLI command

  Background:
    Given an empty directory
    And a command.php file:
      """
      <?php
      /**
       * Run a WP-CLI command with WP_CLI::runcommand();
       *
       * ## OPTIONS
       *
       * <command>
       * : Command to run, quoted.
       *
       * [--launch]
       * : Launch a new process for the command.
       *
       * [--exit_error]
       * : Exit on error.
       *
       * [--return[=<return>]]
       * : Capture and return output.
       *
       * [--parse=<format>]
       * : Parse returned output as a particular format.
       */
      WP_CLI::add_command(
          'run',
          function ( $args, $assoc_args ) {
              $ret = WP_CLI::runcommand( $args[0], $assoc_args );
              $ret = is_object( $ret ) ? (array) $ret : $ret;
              WP_CLI::log( 'returned: ' . var_export( $ret, true ) );
          }
      );
      """
    And a wp-cli.yml file:
      """
      user: admin
      require:
        - command.php
      """
    And a config.yml file:
      """
      user get:
        0: admin
        field: user_email
      """

  Scenario Outline: Run a WP-CLI command and render output
    Given a WP installation
    And a test.php file:
      """
      <?php
      WP_CLI::log( wp_get_current_user()->user_login );
      """

    When I run `wp <flag> run "option get home"`
    Then STDOUT should be:
      """
      https://example.com
      returned: NULL
      """
    And STDERR should be empty
    And the return code should be 0

    When I run `wp <flag> run "eval-file test.php"`
    Then STDOUT should be:
      """
      admin
      returned: NULL
      """
    And STDERR should be empty
    And the return code should be 0

    When I run `WP_CLI_CONFIG_PATH=config.yml wp <flag> run "user get"`
    Then STDOUT should be:
      """
      admin@example.com
      returned: NULL
      """
    And STDERR should be empty
    And the return code should be 0

    Examples:
      | flag        |
      | --no-launch |
      | --launch    |

  Scenario Outline: Run a WP-CLI command and capture output
    Given a WP installation
    And a user-login.php file:
      """
      <?php
      echo wp_get_current_user()->user_login . PHP_EOL;
      """

    When I run `wp run <flag> --return "option get home"`
    Then STDOUT should be:
      """
      returned: 'https://example.com'
      """
    And STDERR should be empty
    And the return code should be 0

    When I run `wp <flag> --return run "eval-file user-login.php"`
    Then STDOUT should be:
      """
      returned: 'admin'
      """
    And STDERR should be empty
    And the return code should be 0

    When I run `wp <flag> --return=stderr run "eval-file user-login.php"`
    Then STDOUT should be:
      """
      returned: ''
      """
    And STDERR should be empty
    And the return code should be 0

    When I run `wp <flag> --return=return_code run "eval-file user-login.php"`
    Then STDOUT should be:
      """
      returned: 0
      """
    And STDERR should be empty
    And the return code should be 0

    When I run `wp <flag> --return=all run "eval-file user-login.php"`
    Then STDOUT should be:
      """
      returned: array (
        'stdout' => 'admin',
        'stderr' => '',
        'return_code' => 0,
      )
      """
    And STDERR should be empty
    And the return code should be 0

    When I run `WP_CLI_CONFIG_PATH=config.yml wp --return <flag> run "user get"`
    Then STDOUT should be:
      """
      returned: 'admin@example.com'
      """
    And STDERR should be empty
    And the return code should be 0

    Examples:
      | flag        |
      | --no-launch |
      | --launch    |

  Scenario Outline: Use 'parse=json' to parse JSON output
    Given a WP installation

    When I run `wp run --return --parse=json <flag> "user get admin --fields=user_login,user_email --format=json"`
    Then STDOUT should be:
      """
      returned: array (
        'user_login' => 'admin',
        'user_email' => 'admin@example.com',
      )
      """

    Examples:
      | flag        |
      | --no-launch |
      | --launch    |

  Scenario Outline: Exit on error by default
    Given a WP installation
    And a test-error.php file:
      """
      <?php
      WP_CLI::error( var_export( get_current_user_id(), true ) );
      """

    When I try `wp run <flag> "eval-file test-error.php"`
    Then STDOUT should be empty
    And STDERR should be:
      """
      Error: 1
      """
    And the return code should be 1

    Examples:
      | flag        |
      | --no-launch |
      | --launch    |

  Scenario Outline: Override erroring on exit
    Given a WP installation
    And a test-error.php file:
      """
      <?php
      WP_CLI::error( var_export( get_current_user_id(), true ) );
      """

    When I try `wp run <flag> --no-exit_error --return=all "eval-file test-error.php"`
    Then STDOUT should be:
      """
      returned: array (
        'stdout' => '',
        'stderr' => 'Error: 1',
        'return_code' => 1,
      )
      """
    And STDERR should be empty
    And the return code should be 0

    When I run `wp <flag> --no-exit_error run "option pluck foo$bar barfoo"`
    Then STDOUT should be:
      """
      returned: NULL
      """
    And STDERR should be empty
    And the return code should be 0

    Examples:
      | flag        |
      | --no-launch |
      | --launch    |

  Scenario Outline: Output using echo and log, success, warning and error
    Given a WP installation
    And a test-output-error.php file:
      """
      <?php
      WP_CLI::log( 'log' );
      echo 'echo';
      WP_CLI::success( 'success' );
      WP_CLI::error( 'error' );
      """
    And a test-output-success.php file:
      """
      <?php
      echo 'echo';
      WP_CLI::log( 'log' );
      WP_CLI::warning( 'warning' );
      WP_CLI::success( 'success' );
      """

    # Note WP_CLI::error() terminates eval processing so needs to be last.
    When I run `wp run <flag> --no-exit_error --return=all "eval-file test-output-error.php"`
    Then STDOUT should be:
      """
      returned: array (
        'stdout' => 'log
      echoSuccess: success',
        'stderr' => 'Error: error',
        'return_code' => 1,
      )
      """
    And STDERR should be empty
    And the return code should be 0

    When I run `wp run <flag> --no-exit_error --return=all "eval-file test-output-success.php"`
    Then STDOUT should be:
      """
      returned: array (
        'stdout' => 'echolog
      Success: success',
        'stderr' => 'Warning: warning',
        'return_code' => 0,
      )
      """
    And STDERR should be empty
    And the return code should be 0

    Examples:
      | flag        |
      | --no-launch |
      | --launch    |

  @less-than-php-8
  Scenario Outline: Installed packages work as expected
    Given a WP installation

    # Allow for composer/ca-bundle using `openssl_x509_parse()` which throws PHP warnings on old versions of PHP.
    When I try `wp package install wp-cli/scaffold-package-command`
    And I run `wp <flag> run "help scaffold package"`
    Then STDOUT should contain:
      """
      wp scaffold package <name>
      """
    And STDERR should be empty

    Examples:
      | flag        |
      | --no-launch |
      | --launch    |

  Scenario Outline: Persists global parameters when supplied interactively
    Given a WP installation in 'foo'

    When I run `wp <flag> --path=foo run "config set test 42 --type=constant"`
    Then STDOUT should be:
      """
      Success: Added the constant 'test' to the 'wp-config.php' file with the value '42'.
      returned: NULL
      """
    And STDERR should be empty
    And the return code should be 0

    Examples:
      | flag        |
      | --no-launch |
      | --launch    |

  Scenario: Persists alias when launching a new process via runcommand
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      user: admin
      require:
        - command.php
      """

    When I run `wp @foo --launch --return run "option get home"`
    Then STDOUT should be:
      """
      returned: 'https://example.com'
      """
    And STDERR should be empty
    And the return code should be 0

  Scenario: Persists global parameters with a leading alias in strict args mode
    Given a cmd.php file:
      """
      <?php
      /**
       * @when before_wp_load
       *
       * [--url=<url>]
       * : Local URL argument.
       */
      $show_args = function ( $args, $assoc_args ) {
          $alias  = (string) WP_CLI::get_runner()->alias;
          $global = (string) WP_CLI::get_config( 'url' );
          $local  = isset( $assoc_args['url'] ) ? (string) $assoc_args['url'] : '';
          WP_CLI::line( "alias={$alias} global={$global} local={$local}" );
      };
      WP_CLI::add_command( 'show-args', $show_args );

      /**
       * @when before_wp_load
       *
       * <command>
       * : Child command to run.
       *
       * [--url=<url>]
       * : Local URL argument.
       */
      $launch_child = function ( $args ) {
          WP_CLI::line( WP_CLI::runcommand( $args[0], [ 'return' => true ] ) );
      };
      WP_CLI::add_command( 'launch-child', $launch_child );
      """
    And a marker.php file:
      """
      <?php
      echo 'MARKER_LOADED' . PHP_EOL;
      """
    And a wp-cli.yml file:
      """
      @foo:
        path: .
        url: alias.dev
      @bar:
        path: .
        url: other.dev
      require:
        - cmd.php
      """

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp @foo --url=bar.dev launch-child "show-args --url=child.dev" --url=parent.dev`
    Then STDOUT should be:
      """
      alias=foo global=bar.dev local=child.dev
      """
    And STDERR should be empty

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp @foo launch-child "show-args" --url=parent.dev`
    Then STDOUT should be:
      """
      alias=foo global=alias.dev local=
      """
    And STDERR should be empty

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp @foo --url=bar.dev launch-child -- "--url=override.dev show-args"`
    Then STDOUT should be:
      """
      alias=foo global=override.dev local=
      """
    And STDERR should be empty

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp @foo --url=bar.dev launch-child "@bar show-args --url=child.dev"`
    Then STDOUT should be:
      """
      alias=bar global=bar.dev local=child.dev
      """
    And STDERR should be empty

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp --alias=foo --url=bar.dev launch-child "@bar show-args"`
    Then STDOUT should be:
      """
      alias=bar global=bar.dev local=
      """
    And STDERR should be empty

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp @foo --require=marker.php launch-child "@bar cli info"`
    Then STDOUT should contain:
      """
      MARKER_LOADED
      """
    And STDOUT should contain:
      """
      WP-CLI version:
      """
    And STDOUT should not contain:
      """
      MARKER_LOADED
      MARKER_LOADED
      """
    And STDERR should be empty

  Scenario Outline: Apply backwards compat conversions
    Given a WP installation

    When I try `wp <flag> run "term url category 1"`
    Then STDOUT should be:
      """
      https://example.com/?cat=1
      returned: NULL
      """
    And STDERR should contain:
      """
      The 'wp term url' syntax is deprecated and will be removed in WP-CLI 4.0. Use 'wp term list --field=url' instead.
      """
    And the return code should be 0

    Examples:
      | flag        |
      | --no-launch |
      | --launch    |

  @skip-windows
  Scenario Outline: Check that proc_open() and proc_close() aren't disabled for launch
    Given a WP installation

    When I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--ddisable_functions=<func>} --launch run "option get home"`
    Then STDERR should contain:
      """
      Error: Cannot do 'launch option': The PHP functions `proc_open()` and/or `proc_close()` are disabled
      """
    And the return code should be 1

    Examples:
      | func       |
      | proc_open  |
      | proc_close |

  # This only exercises the regression when the test suite runs as a non-root
  # user, as root can enter the locked directory regardless of its permissions.
  @skip-windows
  Scenario: Launch a command from a working directory the process cannot enter
    Given a locked-cwd.php file:
      """
      <?php
      WP_CLI::add_command(
          'locked-cwd',
          function () {
              $dir = getcwd() . '/locked';
              mkdir( $dir );
              chdir( $dir );

              // Make sure the test run directory can be cleaned up again.
              register_shutdown_function(
                  static function () use ( $dir ) {
                      chmod( $dir, 0755 );
                  }
              );

              chmod( $dir, 0000 );

              $version = WP_CLI::runcommand(
                  'cli version',
                  array(
                      'launch' => true,
                      'return' => true,
                  )
              );

              WP_CLI::log( 'returned: ' . $version );
          },
          array( 'when' => 'before_wp_load' )
      );
      """
    And a wp-cli.yml file:
      """
      require:
        - locked-cwd.php
      """

    When I run `wp locked-cwd`
    Then STDOUT should contain:
      """
      returned: WP-CLI
      """
    And STDERR should be empty
    And the return code should be 0

  Scenario: Check that command_args provided to runcommand are used in command
    Given a WP installation
    And a custom-cmd.php file:
      """
      <?php
      class Custom_Command extends WP_CLI_Command {

          /**
           * Custom command to test passing command_args via runcommand options
           *
           * @when after_wp_load
           */
          public function echo_test( $args ) {
              $cli_opts = array( 'command_args' => array( '--exec="echo \'test\' . PHP_EOL;"' ) );
              WP_CLI::runcommand( 'option get home', $cli_opts );
          }
          public function bad_path( $args ) {
              $cli_opts = array( 'command_args' => array( '--path=/bad/path' ) );
              WP_CLI::runcommand( 'option get home', $cli_opts );
          }
      }
      WP_CLI::add_command( 'custom-command', 'Custom_Command' );
      """

    When I run `wp --require=custom-cmd.php custom-command echo_test`
    Then STDOUT should be:
      """
      test
      https://example.com
      """

    When I try `wp --require=custom-cmd.php custom-command bad_path`
    Then STDERR should contain:
      """
      The used path is: /bad/path/
      """

  @skip-windows
  Scenario: Check that required files are used from command arguments and ENV VAR (Unix)
    Given a WP installation
    And a custom-cmd.php file:
      """
      <?php
      class Custom_Command extends WP_CLI_Command {
          /**
           * Custom command to test passing command_args via runcommand options
           *
           * @when after_wp_load
           */
          public function echo_test( $args ) {
              echo 'test' . PHP_EOL;
          }
      }
      WP_CLI::add_command( 'custom-command', 'Custom_Command' );
      """
    And a env.php file:
      """
      <?php
      echo 'ENVIRONMENT REQUIRE' . PHP_EOL;
      """
    And a env-2.php file:
      """
      <?php
      echo 'ENVIRONMENT REQUIRE 2' . PHP_EOL;
      """

    When I run `WP_CLI_REQUIRE=env.php wp eval "return null;" --skip-wordpress`
    Then STDOUT should be:
      """
      ENVIRONMENT REQUIRE
      """

    When I run `WP_CLI_REQUIRE=env.php wp --require=custom-cmd.php custom-command echo_test`
    Then STDOUT should be:
      """
      ENVIRONMENT REQUIRE
      test
      """

    When I run `WP_CLI_REQUIRE="env.php,env-2.php" wp --require=custom-cmd.php custom-command echo_test`
    Then STDOUT should be:
      """
      ENVIRONMENT REQUIRE
      ENVIRONMENT REQUIRE 2
      test
      """

  @skip-windows
  Scenario: Only required files from the WP_CLI_REQUIRE env var are loaded for protected commands (Unix)
    Given an empty directory
    And a env.php file:
      """
      <?php
      echo 'ENVIRONMENT REQUIRE' . PHP_EOL;
      """
    And a cmd.php file:
      """
      <?php
      echo 'COMMAND REQUIRE' . PHP_EOL;
      """

    # Files from `--require` and config files are skipped, so broken extension code can't break protected commands.
    When I run `wp --require=cmd.php cli info`
    Then STDOUT should not contain:
      """
      COMMAND REQUIRE
      """

    # Files from the environment are set by whoever invokes WP-CLI itself and still get loaded.
    When I run `WP_CLI_REQUIRE=env.php wp --require=cmd.php cli info`
    Then STDOUT should contain:
      """
      ENVIRONMENT REQUIRE
      """
    And STDOUT should not contain:
      """
      COMMAND REQUIRE
      """

  @require-windows
  Scenario: Only required files from the WP_CLI_REQUIRE env var are loaded for protected commands (Windows)
    Given an empty directory
    And a env.php file:
      """
      <?php
      echo 'ENVIRONMENT REQUIRE' . PHP_EOL;
      """
    And a cmd.php file:
      """
      <?php
      echo 'COMMAND REQUIRE' . PHP_EOL;
      """

    # Files from `--require` and config files are skipped, so broken extension code can't break protected commands.
    When I run `wp --require=cmd.php cli info`
    Then STDOUT should not contain:
      """
      COMMAND REQUIRE
      """

    # Files from the environment are set by whoever invokes WP-CLI itself and still get loaded.
    When I run `set WP_CLI_REQUIRE=env.php&& wp --require=cmd.php cli info`
    Then STDOUT should contain:
      """
      ENVIRONMENT REQUIRE
      """
    And STDOUT should not contain:
      """
      COMMAND REQUIRE
      """

  @require-windows
  Scenario: Check that required files are used from command arguments and ENV VAR (Windows)
    Given a WP installation
    And a custom-cmd.php file:
      """
      <?php
      class Custom_Command extends WP_CLI_Command {
          /**
           * Custom command to test passing command_args via runcommand options
           *
           * @when after_wp_load
           */
          public function echo_test( $args ) {
              echo 'test' . PHP_EOL;
          }
      }
      WP_CLI::add_command( 'custom-command', 'Custom_Command' );
      """
    And a env.php file:
      """
      <?php
      echo 'ENVIRONMENT REQUIRE' . PHP_EOL;
      """
    And a env-2.php file:
      """
      <?php
      echo 'ENVIRONMENT REQUIRE 2' . PHP_EOL;
      """

    When I run `set WP_CLI_REQUIRE=env.php&& wp eval "return null;" --skip-wordpress`
    Then STDOUT should be:
      """
      ENVIRONMENT REQUIRE
      """

    When I run `set WP_CLI_REQUIRE=env.php&& wp --require=custom-cmd.php custom-command echo_test`
    Then STDOUT should be:
      """
      ENVIRONMENT REQUIRE
      test
      """

    When I run `set WP_CLI_REQUIRE=env.php,env-2.php&& wp --require=custom-cmd.php custom-command echo_test`
    Then STDOUT should be:
      """
      ENVIRONMENT REQUIRE
      ENVIRONMENT REQUIRE 2
      test
      """

  Scenario: WP_CLI::runcommand() captures large STDERR and STDOUT without deadlocking
    Given an empty directory
    And a cmd.php file:
      """
      <?php
      /**
       * Write >64KB to STDERR before writing to STDOUT.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'noisy-child',
          function () {
              fwrite( STDERR, str_repeat( 'E', 200000 ) );
              fwrite( STDOUT, str_repeat( 'O', 200000 ) );
          }
      );

      /**
       * Run noisy-child in a subprocess and capture both streams.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'run-noisy-child',
          function () {
              $result = WP_CLI::runcommand(
                  'noisy-child',
                  [
                      'return' => 'all',
                  ]
              );
              WP_CLI::line( 'stdout=' . strlen( $result->stdout ) . ' stderr=' . strlen( $result->stderr ) );
          }
      );
      """
    And a wp-cli.yml file:
      """
      require:
        - cmd.php
      """

    When I run `wp run-noisy-child`
    Then STDERR should be empty
    And STDOUT should be:
      """
      stdout=200000 stderr=200000
      """

  Scenario: In-process runcommand captures exits from commands and helpers
    Given an empty directory
    And a session_no file:
      """
      n
      n
      """
    And a halt-cmd.php file:
      """
      <?php
      WP_CLI::add_command(
          'halt-five',
          function () {
              WP_CLI::halt( 5 );
          },
          [ 'when' => 'before_wp_load' ]
      );

      WP_CLI::add_command(
          'ask-confirm',
          function () {
              WP_CLI::confirm( 'Proceed?' );
              WP_CLI::halt( 9 );
          },
          [ 'when' => 'before_wp_load' ]
      );

      WP_CLI::add_command(
          'fail-launch',
          function () {
              $php = escapeshellarg( WP_CLI\Utils\get_php_binary() );
              WP_CLI::launch( $php . ' -r ' . escapeshellarg( 'exit( 7 );' ) );
          },
          [ 'when' => 'before_wp_load' ]
      );

      WP_CLI::add_command(
          'fail-nested-runcommand',
          function () {
              WP_CLI::runcommand( 'halt-five', [ 'launch' => true ] );
          },
          [ 'when' => 'before_wp_load' ]
      );

      WP_CLI::add_command(
          'nested-in-process-confirm',
          function () {
              $inner = WP_CLI::runcommand(
                  'halt-five',
                  [
                      'launch'     => false,
                      'exit_error' => false,
                      'return'     => 'return_code',
                  ]
              );
              if ( 5 !== $inner ) {
                  WP_CLI::halt( 8 );
              }
              WP_CLI::confirm( 'Proceed?' );
              WP_CLI::halt( 9 );
          },
          [ 'when' => 'before_wp_load' ]
      );

      WP_CLI::add_command(
          'nested-in-process-exit-error',
          function () {
              WP_CLI::runcommand(
                  'fail-launch',
                  [
                      'launch' => false,
                      'return' => 'all',
                  ]
              );
              WP_CLI::halt( 9 );
          },
          [ 'when' => 'before_wp_load' ]
      );

      WP_CLI::add_command(
          'fail-editor',
          function () {
              $php = escapeshellarg( WP_CLI\Utils\get_php_binary() );
              putenv( 'EDITOR=' . $php . ' -r ' . escapeshellarg( 'exit( 3 );' ) );
              WP_CLI\Utils\launch_editor_for_input( 'hello', 'test' );
          },
          [ 'when' => 'before_wp_load' ]
      );

      WP_CLI::add_command(
          'check-halts',
          function () {
              putenv( 'PAGER=cat' );
              $options  = [
                  'launch'     => false,
                  'exit_error' => false,
                  'return'     => 'return_code',
              ];
              $missing  = WP_CLI::runcommand( 'cli alias get', $options );
              $help     = WP_CLI::runcommand(
                  'help cli version',
                  [
                      'launch'     => false,
                      'exit_error' => false,
                      'return'     => 'all',
                  ]
              );
              $has_help = false !== strpos( $help->stdout, 'wp cli version' ) ? 'yes' : 'no';
              WP_CLI::line( "missing_arg={$missing}" );
              WP_CLI::line( "help={$help->return_code}:{$has_help}" );

              $cases = [
                  'confirm'           => 'ask-confirm',
                  'launch'            => 'fail-launch',
                  'nested'            => 'fail-nested-runcommand',
                  'nested_in_process' => 'nested-in-process-confirm',
                  'nested_exit_error' => 'nested-in-process-exit-error',
                  'editor'            => 'fail-editor',
              ];
              foreach ( $cases as $label => $cmd ) {
                  $code = WP_CLI::runcommand( $cmd, $options );
                  WP_CLI::line( "{$label}={$code}" );
              }
          },
          [ 'when' => 'before_wp_load' ]
      );
      """
    And a wp-cli.yml file:
      """
      require:
        - halt-cmd.php
      """

    When I run `wp check-halts < session_no`
    Then STDERR should be empty
    And STDOUT should contain:
      """
      missing_arg=1
      help=0:yes
      """
    And STDOUT should contain:
      """
      confirm=0
      launch=7
      nested=5
      """
    And STDOUT should contain:
      """
      nested_in_process=0
      nested_exit_error=7
      editor=3
      """
    And STDOUT should not contain:
      """
      wp cli version
      """

  Scenario: Child command overrides parent single-value runtime argument
    Given an empty directory
    And a command.php file:
      """
      <?php
      WP_CLI::add_command(
          'test-single-override',
          function () {
              $out = WP_CLI::runcommand( 'eval "echo WP_CLI::get_config( \'url\' );" --skip-wordpress --url=child.local', [ 'return' => true ] );
              WP_CLI::line( "child_url={$out}" );
          },
          [ 'when' => 'before_wp_load' ]
      );
      """

    When I run `wp --skip-wordpress --require=command.php --url=parent.local test-single-override`
    Then STDOUT should contain:
      """
      child_url=child.local
      """

  Scenario: Child command accumulates list runtime arguments in order
    Given an empty directory
    And a command.php file:
      """
      <?php
      WP_CLI::add_command(
          'test-list-accumulate',
          function () {
              $out = WP_CLI::runcommand( 'eval "echo \'C\';" --skip-wordpress --exec="echo \'B\';"', [ 'return' => true ] );
              WP_CLI::line( "child_out=[{$out}]" );
          },
          [ 'when' => 'before_wp_load' ]
      );
      """

    When I run `wp --skip-wordpress --require=command.php --exec="echo 'A';" test-list-accumulate`
    Then STDOUT should contain:
      """
      child_out=[ABC]
      """

  Scenario: Parent --require still applies when child command adds its own --require
    Given an empty directory
    And a parent-cmd.php file:
      """
      <?php
      WP_CLI::add_command(
          'parent-registered-cmd',
          function () {
              WP_CLI::line( defined( 'CHILD_HELPER_LOADED' ) ? 'helper-ok:executed-from-parent-require' : 'no-helper' );
          },
          [ 'when' => 'before_wp_load' ]
      );
      """
    And a child-helper.php file:
      """
      <?php
      define( 'CHILD_HELPER_LOADED', true );
      """
    And a runner.php file:
      """
      <?php
      $out = WP_CLI::runcommand( 'parent-registered-cmd --skip-wordpress --require=child-helper.php', [ 'return' => true ] );
      WP_CLI::line( $out );
      """

    When I run `wp --skip-wordpress --require=parent-cmd.php eval-file runner.php`
    Then STDOUT should contain:
      """
      helper-ok:executed-from-parent-require
      """
