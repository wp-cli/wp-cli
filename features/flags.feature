Feature: Global flags

  @require-wp-5.5
  Scenario: Setting the URL
    Given a WP installation
    And a eval-server.php file:
      """
      <?php
      echo json_encode( $_SERVER );
      """

    When I run `wp --url=localhost:8001 eval-file eval-server.php`
    Then STDOUT should be JSON containing:
      """
      {
        "HTTP_HOST": "localhost:8001",
        "SERVER_NAME": "localhost",
        "SERVER_PORT": 8001
      }
      """

  @less-than-wp-5.5
  Scenario: Setting the URL
    Given a WP installation
    And a eval-server.php file:
      """
      <?php
      echo json_encode( $_SERVER );
      """

    When I run `wp --url=localhost:8001 eval-file eval-server.php`
    Then STDOUT should be JSON containing:
      """
      {
        "HTTP_HOST": "localhost:8001",
        "SERVER_NAME": "localhost",
        "SERVER_PORT": "8001"
      }
      """

  Scenario: Setting the URL on multisite
    Given a WP multisite installation
    And I run `wp site create --slug=foo`

    When I run `wp --url=example.com/foo option get home`
    Then STDOUT should contain:
      """
      example.com/foo
      """

  Scenario: Invalid URL
    Given a WP multisite installation

    When I try `wp post list --url=invalid.example.com`
    Then STDERR should be:
      """
      Error: Site 'invalid.example.com' not found. Verify `--url=<url>` matches an existing site.
      """

  Scenario: Empty URL
    Given a WP installation

    When I try `wp post list --url`
    Then STDERR should be:
      """
      Warning: The --url parameter expects a value.
      """

  Scenario: Empty URL on multisite
    Given a WP multisite installation

    When I try `wp post list --url`
    Then STDERR should contain:
      """
      Warning: The --url parameter expects a value.
      """

  Scenario: Malformed URL with missing slash in protocol
    Given a WP installation

    When I try `wp eval "echo 'done';" --url=http:/example.com`
    Then STDERR should be:
      """
      Warning: The --url parameter value 'http:/example.com' is not valid. Check for typos in the protocol, e.g. 'http://' not 'http:/'.
      """
    And STDOUT should contain:
      """
      done
      """

  Scenario: Malformed URL with missing slash in protocol on multisite
    Given a WP multisite installation

    When I try `wp eval "echo 'done';" --url=http:/example.com`
    Then STDERR should contain:
      """
      Warning: The --url parameter value 'http:/example.com' is not valid. Check for typos in the protocol, e.g. 'http://' not 'http:/'.
      """

  Scenario: Quiet run
    Given a WP installation

    When I try `wp non-existing-command --quiet`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: 'non-existing-command' is not a registered wp command. See 'wp help' for available commands.
      """

  @less-than-php-8
  Scenario: Debug run
    Given a WP installation

    When I run `wp eval "echo CONST_WITHOUT_QUOTES;"`
    Then STDOUT should be:
      """
      CONST_WITHOUT_QUOTES
      """
    And STDERR should be empty
    And the return code should be 0

    When I try `wp eval "echo CONST_WITHOUT_QUOTES;" --debug`
    Then the return code should be 0
    And STDOUT should be:
      """
      CONST_WITHOUT_QUOTES
      """
    And STDERR should contain:
      """
      Use of undefined constant CONST_WITHOUT_QUOTES
      """

  Scenario: Setting the WP user
    Given a WP installation

    When I run `wp eval "var_export( is_user_logged_in() );"`
    Then STDOUT should be:
      """
      false
      """
    And STDERR should be empty

    When I run `wp --user=admin eval "echo wp_get_current_user()->user_login;"`
    Then STDOUT should be:
      """
      admin
      """
    And STDERR should be empty

    When I run `wp --user=admin@example.com eval "echo wp_get_current_user()->user_login;"`
    Then STDOUT should be:
      """
      admin
      """
    And STDERR should be empty

    When I try `wp --user=non-existing-user eval "echo wp_get_current_user()->user_login;"`
    Then the return code should be 1
    And STDERR should be:
      """
      Error: Invalid user ID, email or login: 'non-existing-user'
      """

  Scenario: Warn when provided user is ambiguous
    Given a WP installation

    When I run `wp --user=1 eval "echo wp_get_current_user()->user_email;"`
    Then STDOUT should be:
      """
      admin@example.com
      """
    And STDERR should be empty

    When I run `wp user create 1 user1@example.com`
    Then STDOUT should contain:
      """
      Success:
      """

    When I try `wp --user=1 eval "echo wp_get_current_user()->user_email;"`
    Then STDOUT should be:
      """
      admin@example.com
      """
    And STDERR should be:
      """
      Warning: Ambiguous user match detected (both ID and user_login exist for identifier '1'). WP-CLI will default to the ID, but you can force user_login instead with WP_CLI_FORCE_USER_LOGIN=1.
      """

    When I run `WP_CLI_FORCE_USER_LOGIN=1 wp --user=1 eval "echo wp_get_current_user()->user_email;"`
    Then STDOUT should be:
      """
      user1@example.com
      """
    And STDERR should be empty

    When I run `wp --user=user1@example.com eval "echo wp_get_current_user()->user_email;"`
    Then STDOUT should be:
      """
      user1@example.com
      """
    And STDERR should be empty

    When I try `WP_CLI_FORCE_USER_LOGIN=1 wp --user=user1@example.com eval "echo wp_get_current_user()->user_email;"`
    Then STDERR should be:
      """
      Error: Invalid user login: 'user1@example.com'
      """

  Scenario: Using a custom logger
    Given an empty directory
    And a custom-logger.php file:
      """
      <?php
      class Dummy_Logger {

          public function __call( $method, $args ) {
              echo "log: called '$method' method";
          }
      }

      WP_CLI::set_logger( new Dummy_Logger() );
      """

    When I try `wp --require=custom-logger.php is-installed`
    Then STDOUT should contain:
      """
      log: called 'error' method
      """
    And STDERR should be empty
    And the return code should be 1

  Scenario: Using --require
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      /**
       * @when before_wp_load
       */
      class Test_Command extends WP_CLI_Command {

          public function req( $args, $assoc_args ) {
              WP_CLI::line( $args[0] );
          }
      }

      WP_CLI::add_command( 'test', 'Test_Command' );
      """

    And a foo.php file:
      """
      <?php echo basename( __FILE__ ) . "\n";
      """

    And a bar.php file:
      """
      <?php echo basename( __FILE__ ) . "\n";
      """

    And a wp-cli.yml file:
      """
      require:
        - foo.php
        - bar.php
      """

    And a wp-cli2.yml file:
      """
      require: custom-cmd.php
      """

    When I run `wp --require=custom-cmd.php test req "This is a custom command."`
    Then STDOUT should be:
      """
      foo.php
      bar.php
      This is a custom command.
      """

    When I run `WP_CLI_CONFIG_PATH=wp-cli2.yml wp test req "This is a custom command."`
    Then STDOUT should contain:
      """
      This is a custom command.
      """

  # TODO: Fix test for Windows.
  @skip-windows
  Scenario: Using --require with globs
    Given an empty directory
    And a foober/foo.php file:
      """
      <?php echo basename( __FILE__ ) . "\n";
      """
    And a foober/bar.php file:
      """
      <?php echo basename( __FILE__ ) . "\n";
      """
    And a doobie/doo.php file:
      """
      <?php echo basename( __FILE__ ) . "\n";
      """

    And a wp-cli.yml file:
      """
      require: foober/*.php
      """

    When I run `wp`
    Then STDOUT should contain:
      """
      bar.php
      foo.php
      """
    When I run `wp --require=doobie/*.php`
    Then STDOUT should contain:
      """
      doo.php
      """

    # The glob is relative to the config file, not to the current directory.
    When I run `wp` from 'doobie'
    Then STDOUT should contain:
      """
      bar.php
      foo.php
      """

  Scenario: Enabling/disabling color
    Given a WP installation

    When I try `wp --no-color non-existent-command`
    Then STDERR should be:
      """
      Error: 'non-existent-command' is not a registered wp command. See 'wp help' for available commands.
      """

    When I try `wp --color non-existent-command`
    Then STDERR should strictly contain:
      """
      [31;1mError:
      """

  Scenario: Use `WP_CLI_STRICT_ARGS_MODE` to distinguish between global and local args
    Given an empty directory
    And a cmd.php file:
      """
      <?php
      /**
       * @when before_wp_load
       *
       * [--url=<url>]
       * : URL passed to the callback.
       */
      $cmd_test = function ( $args, $assoc_args ) {
          $url = WP_CLI::get_runner()->config['url'] ? ' ' . WP_CLI::get_runner()->config['url'] : '';
          WP_CLI::log( 'global:' . $url );
          $url = isset( $assoc_args['url'] ) ? ' ' . $assoc_args['url'] : '';
          WP_CLI::log( 'local:' . $url );
      };
      WP_CLI::add_command( 'cmd-test', $cmd_test );
      """
    And a wp-cli.yml file:
      """
      require:
        - cmd.php
      """

    When I run `wp cmd-test --url=foo.dev`
    Then STDOUT should be:
      """
      global: foo.dev
      local:
      """

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp cmd-test --url=foo.dev`
    Then STDOUT should be:
      """
      global:
      local: foo.dev
      """

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp --url=bar.dev cmd-test --url=foo.dev`
    Then STDOUT should be:
      """
      global: bar.dev
      local: foo.dev
      """

  Scenario: `WP_CLI_STRICT_ARGS_MODE` preserves unknown global flags like `--info` and `--version`
    Given an empty directory

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp --info`
    Then STDOUT should contain:
      """
      WP-CLI version:
      """
    And STDOUT should not contain:
      """
      wp <command>
      """

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp --version`
    Then STDOUT should contain:
      """
      WP-CLI
      """
    And STDOUT should not contain:
      """
      wp <command>
      """

  Scenario: Unknown global flags are forwarded in `WP_CLI_STRICT_ARGS_MODE`
    Given an empty directory
    And a cmd.php file:
      """
      <?php
      /**
       * @when before_wp_load
       */
      $cmd_test = function ( $args, $assoc_args ) {
          if ( ! isset( $assoc_args['custom'] ) ) {
              WP_CLI::log( 'custom:not-set' );
          } elseif ( is_array( $assoc_args['custom'] ) ) {
              WP_CLI::log( 'custom:' . implode( ',', $assoc_args['custom'] ) );
          } elseif ( is_bool( $assoc_args['custom'] ) ) {
              WP_CLI::log( 'custom:' . ( $assoc_args['custom'] ? 'true' : 'false' ) );
          } else {
              WP_CLI::log( 'custom:' . $assoc_args['custom'] );
          }
      };
      WP_CLI::add_command( 'cmd-test', $cmd_test );
      """
    And a wp-cli.yml file:
      """
      require:
        - cmd.php
      """

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp --custom=val cmd-test`
    Then STDOUT should be:
      """
      custom:val
      """

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp --custom=one --custom=two cmd-test`
    Then STDOUT should be:
      """
      custom:one,two
      """

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp --custom cmd-test`
    Then STDOUT should be:
      """
      custom:true
      """

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp --custom --no-custom cmd-test`
    Then STDOUT should be:
      """
      custom:false
      """

  Scenario: Using --http=<url> requires wp-cli/restful
    Given an empty directory

    When I try `wp --http=foo.dev`
    Then STDERR should be:
      """
      Error: RESTful WP-CLI needs to be installed. Try 'wp package install wp-cli/restful'.
      """

  @skip-windows @skip-macos
  Scenario: Strict args mode should be passed on to ssh
    When I try `WP_CLI_STRICT_ARGS_MODE=1 wp --debug --ssh=/ --ssh-args="-o BatchMode=yes" --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh '-o BatchMode=yes' -T -vvv '' 'WP_CLI_STRICT_ARGS_MODE=1 WP_CLI_SSH_RUN=1 wp
      """

  @skip-windows @skip-macos
  Scenario: SSH flag should support changing directories
    When I try `wp --debug --ssh=wordpress:/my/path --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'wordpress' 'cd '\''/my/path'\''; WP_CLI_SSH_RUN=1 wp
      """

  @skip-windows @skip-macos
  Scenario: SSH flag should support Docker
    When I try `WP_CLI_DOCKER_NO_INTERACTIVE=1 wp --debug --ssh=docker:user@wordpress --version`
    Then STDERR should contain:
      """
      Running SSH command: docker exec --user 'user' 'wordpress' sh -c
      """

  @skip-windows @skip-macos
  Scenario: SSH flag should support Docker Compose Run
    When I try `WP_CLI_DOCKER_NO_INTERACTIVE=1 wp --debug --ssh=docker-compose-run:user@wordpress --version`
    Then STDERR should match /Running SSH command: (docker compose|docker-compose) run --user 'user' (-T )?-e WP_CLI_SSH_RUN=1 'wordpress' wp/

  @skip-windows @skip-macos
  Scenario: Root-level ssh config should support Docker scheme
    Given an empty directory
    And a wp-cli.yml file:
      """
      ssh: docker:user@wordpress
      """
    When I try `WP_CLI_DOCKER_NO_INTERACTIVE=1 wp --debug --version`
    Then STDERR should contain:
      """
      Running SSH command: docker exec --user 'user' 'wordpress' sh -c
      """

  @skip-windows @skip-macos
  Scenario: Root-level ssh config should support Docker scheme with an alias
    Given an empty directory
    And a wp-cli.yml file:
      """
      ssh: docker:user@wordpress
      @local:
        path: /var/www/html
      """
    When I try `WP_CLI_DOCKER_NO_INTERACTIVE=1 wp @local --debug --version`
    Then STDERR should contain:
      """
      Running SSH command: docker exec --user 'user' --workdir '/var/www/html'
      """

  Scenario: wp cli info skips WordPress loading when already running inside container
    Given an empty directory
    And a wp-cli.yml file:
      """
      ssh: docker:user@wordpress
      """
    When I try `WP_CLI_SSH_RUN=1 wp cli info --debug`
    Then STDOUT should contain:
      """
      WP-CLI version:
      """
    And STDERR should contain:
      """
      Skipping SSH from config file: already running inside an SSH/container session.
      """

  @skip-windows @skip-macos
  Scenario: SSH args should be passed to SSH command
    When I try `wp --debug --ssh=wordpress --ssh-args="-o ConnectTimeout=5" --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh '-o ConnectTimeout=5' -T -vvv 'wordpress' 'WP_CLI_SSH_RUN=1 wp
      """

  @skip-windows @skip-macos
  Scenario: Multiple SSH args should be passed to SSH command
    When I try `wp --debug --ssh=wordpress --ssh-args="-o ConnectTimeout=5" --ssh-args="-o ServerAliveInterval=10" --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh '-o ConnectTimeout=5' '-o ServerAliveInterval=10' -T -vvv 'wordpress' 'WP_CLI_SSH_RUN=1 wp
      """

  @skip-windows @skip-macos
  Scenario: SSH args should be passed to Docker command
    When I try `WP_CLI_DOCKER_NO_INTERACTIVE=1 wp --debug --ssh=docker:wordpress --ssh-args="--env MY_VAR=value" --version`
    Then STDERR should contain:
      """
      Running SSH command: docker exec '--env MY_VAR=value' 'wordpress' sh -c
      """

  @skip-windows @skip-macos
  Scenario: SSH arguments with a trailing newline should be escaped
    # A trailing newline used to satisfy the "safe characters" check because
    # PCRE's $ anchor also matches just before a final newline, letting the
    # argument reach the remote shell unquoted.
    When I try `newline_arg="$(printf 'foo\nx')"; wp --debug --ssh=wordpress option get "${newline_arg%x}"`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'wordpress' 'WP_CLI_SSH_RUN=1 wp --debug option get '\''foo
      '\'''
      """

  Scenario: SSH connection string with leading hyphen in host should error
    # The payload must not contain a slash, as that would be parsed as the path
    # and thus separated from the host.
    Given an empty directory

    When I try `wp --ssh="-oProxyCommand=touch pwn.txt" cli info`
    Then STDERR should contain:
      """
      Error: Invalid SSH host: value cannot start with a hyphen.
      """
    And the return code should be 1
    And the pwn.txt file should not exist

  Scenario: SSH connection string with leading hyphen in user should error
    When I try `wp --ssh="-user@example.com" cli info`
    Then STDERR should contain:
      """
      Error: Invalid SSH user: value cannot start with a hyphen.
      """
    And the return code should be 1

  Scenario: Customize config-spec with WP_CLI_CONFIG_SPEC_FILTER_CALLBACK
    Given a WP installation
    And a wp-cli-early-require.php file:
      """
      <?php
      function wp_cli_remove_user_arg( $spec ) {
          unset( $spec['user'] );
          return $spec;
      }
      define( 'WP_CLI_CONFIG_SPEC_FILTER_CALLBACK', 'wp_cli_remove_user_arg' );
      """

    When I run `WP_CLI_EARLY_REQUIRE=wp-cli-early-require.php wp help`
    Then STDOUT should not contain:
      """
      --user=<id|login|email>
      """

    When I run `wp help`
    Then STDOUT should contain:
      """
      --user=<id|login|email>
      """

  Scenario: Double dash delimiter separates options from operands
    Given an empty directory
    And a test-cmd.php file:
      """
      <?php
      /**
       * Test command to echo positional arguments.
       *
       * @when before_wp_load
       */
      $test_cmd = function ( $args, $assoc_args ) {
          WP_CLI::log( 'Positional args: ' . implode( ', ', $args ) );
          WP_CLI::log( 'Assoc args: ' . json_encode( $assoc_args ) );
      };
      WP_CLI::add_command( 'test-args', $test_cmd );
      """

    # Arguments after -- should be treated as positional
    When I run `wp --require=test-cmd.php test-args foo -- --bar --baz=value`
    Then STDOUT should be:
      """
      Positional args: foo, --bar, --baz=value
      Assoc args: []
      """

    # -- should work between command and operands
    When I run `wp --require=test-cmd.php test-args -- --option=value --no-color`
    Then STDOUT should be:
      """
      Positional args: --option=value, --no-color
      Assoc args: []
      """

    # Global args before -- should still work
    When I run `wp --require=test-cmd.php test-args foo -- --path=/some/path`
    Then STDOUT should be:
      """
      Positional args: foo, --path=/some/path
      Assoc args: []
      """

  Scenario: Double dash delimiter prevents global option parsing after delimiter
    Given an empty directory
    And a test-cmd.php file:
      """
      <?php
      /**
       * Test command to verify global options are not parsed after --.
       *
       * @when before_wp_load
       */
      $test_cmd = function ( $args, $assoc_args ) {
          // If --require was parsed as a global option, this file would fail to load
          // because /nonexistent doesn't exist. If we get here, -- worked correctly.
          WP_CLI::log( 'Args: ' . implode( ', ', $args ) );
      };
      WP_CLI::add_command( 'test-global', $test_cmd );
      """

    # Without --, --require would be parsed as a global option and fail
    When I run `wp --require=test-cmd.php test-global foo -- --require=/nonexistent`
    Then STDOUT should be:
      """
      Args: foo, --require=/nonexistent
      """
    And the return code should be 0
