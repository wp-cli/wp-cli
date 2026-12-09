Feature: Prompt user for input

  Scenario: Flag prompt should be case insensitive
    Given an empty directory
    And a cmd.php file:
      """
      <?php
      /**
       * Test that the flag prompt is case insensitive.
       *
       * ## OPTIONS
       *
       * [--flag]
       * : An optional flag
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'test-prompt',
          function ( $_, $assoc_args ) {
              var_dump( WP_CLI\Utils\get_flag_value( $assoc_args, 'flag' ) );
          }
      );
      """
    And a uppercase-session file:
      """
      Y
      """
    And a lowercase-session file:
      """
      y
      """
    And a wp-cli.yml file:
      """
      require:
        - cmd.php
      """

    When I run `wp test-prompt --prompt < uppercase-session`
    Then STDOUT should contain:
      """
      bool(true)
      """

    When I run `wp test-prompt --prompt < lowercase-session`
    Then STDOUT should contain:
      """
      bool(true)
      """

  Scenario: Prompt should work with it has a value
    Given an empty directory
    And a command-foobar.php file:
      """
      <?php
      /**
       * Test that the flag prompt is case insensitive.
       *
       * ## OPTIONS
       *
       * <arg>
       * : An positional arg.
       *
       * [--flag1=<value>]
       * : An optional flag
       *
       * [--flag2=<value>]
       * : An optional flag
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'foobar',
          function ( $_, $assoc_args ) {
              WP_CLI::line( 'arg: ' . $_[0] );
              WP_CLI::line( 'flag1: ' . $assoc_args['flag1'] );
          }
      );
      """
    And a wp-cli.yml file:
      """
      require:
        - command-foobar.php
      """

    When I run `echo bar | wp foobar foo --prompt=flag1`
    Then the return code should be 0
    And STDERR should be empty
    And STDOUT should contain:
      """
      arg: foo
      """
    And STDOUT should contain:
      """
      flag1: bar
      """

    When I run `wp foobar foo --prompt --help`
    Then STDOUT should contain:
      """
      wp foobar
      """
    And STDERR should be empty

  Scenario: Prompt should skip arguments that are already provided
    Given an empty directory
    And a cmd.php file:
      """
      <?php
      /**
       * Test that the flag prompt is case insensitive.
       *
       * ## OPTIONS
       *
       * <arg1>
       * : A positional arg.
       *
       * <arg2>
       * : A positional arg.
       *
       * [--flag1=<value>]
       * : A flag.
       *
       * [--flag2=<value>]
       * : A flag.
       *
       * [--flag3=<value>]
       * : A flag.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'test-prompt',
          function ( $args, $assoc_args ) {
              WP_CLI::line( 'arg1: ' . $args[0] );
              WP_CLI::line( 'arg2: ' . $args[1] );
              WP_CLI::line( 'flag1: ' . $assoc_args['flag1'] );
              WP_CLI::line( 'flag2: ' . $assoc_args['flag2'] );
              WP_CLI::line( 'flag3: ' . $assoc_args['flag3'] );
          }
      );
      """
    And a value-file file:
      """
      positional2
      value2
      """
    And a wp-cli.yml file:
      """
      require:
        - cmd.php
      """

    When I run `wp test-prompt positional1 --flag1=value1 --flag3=value3 --prompt < value-file`
    Then the return code should be 0
    And STDERR should be empty
    And STDOUT should contain:
      """
      arg1: positional1
      """
    And STDOUT should contain:
      """
      arg2: positional2
      """
    And STDOUT should contain:
      """
      flag1: value1
      """
    And STDOUT should contain:
      """
      flag2: value2
      """
    And STDOUT should contain:
      """
      flag3: value3
      """

  Scenario: Prompt should show full command after inputs
    Given a WP installation
    And a value-file file:
      """
      post_title,post_name,post_status
      csv
      """
    When I run `wp post create --post_title="Publish post" --post_content="Publish post content" --post_status="publish"`
    Then STDOUT should not be empty

    When I run `wp post create --post_title="Publish post 2" --post_content="Publish post content" --post_status="publish"`
    Then STDOUT should not be empty

    When I run `wp post list --post_type=post --prompt=fields,format < value-file`
    Then STDOUT should match #wp post list --post_type='post' --fields='post_title,post_name,post_status' --format='csv'|wp post list --post_type="post" --fields="post_title,post_name,post_status" --format="csv"#
    And STDOUT should contain:
      """
      post_title,post_name,post_status
      """
    And STDOUT should contain:
      """
      "Publish post 2",publish-post-2,publish
      """
    And STDOUT should contain:
      """
      "Publish post",publish-post,publish
      """
    And STDOUT should contain:
      """
      "Hello world!",hello-world,publish
      """

  Scenario: Prompt should show positional arguments
    Given a WP installation
    And a value-file file:
      """
      category
      General
      general



      """

    When I run `wp term create --prompt < value-file`
    Then STDOUT should match #wp term create 'category' 'General' --slug='general'|wp term create "category" "General" --slug="general"#
    And STDOUT should contain:
      """
      Created category
      """

  # Skip on Windows due to output differences. PowerShell masks the `--password` argument name.
  # TODO: Investigate.
  @skip-windows
  Scenario: Prompt should mask sensitive argument values
    Given an empty directory
    And a cmd.php file:
      """
      <?php
      /**
       * Test that sensitive arguments are masked in output.
       *
       * ## OPTIONS
       *
       * [--username=<value>]
       * : A username.
       *
       * [--password=<value>]
       * : A password that should be masked.
       * ---
       * sensitive: true
       * ---
       *
       * [--api-key=<value>]
       * : An API key that should be masked.
       * ---
       * sensitive: true
       * ---
       *
       * [--token|access-token=<value>]
       * : A token with an alias that should be masked.
       * ---
       * sensitive: true
       * ---
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'test-sensitive',
          function ( $args, $assoc_args ) {
              WP_CLI::line( 'username: ' . ( isset( $assoc_args['username'] ) ? $assoc_args['username'] : 'none' ) );
              WP_CLI::line( 'password: ' . ( isset( $assoc_args['password'] ) ? $assoc_args['password'] : 'none' ) );
              WP_CLI::line( 'api-key: ' . ( isset( $assoc_args['api-key'] ) ? $assoc_args['api-key'] : 'none' ) );
              WP_CLI::line( 'token: ' . ( isset( $assoc_args['token'] ) ? $assoc_args['token'] : 'none' ) );
          }
      );
      """
    And a value-file file:
      """
      admin
      secretpassword123
      myapikey456
      mytoken789
      """
    And a wp-cli.yml file:
      """
      require:
        - cmd.php
      """

    When I run `wp test-sensitive --prompt < value-file`
    Then the return code should be 0
    And STDERR should be empty
    And STDOUT should contain:
      """
      username: admin
      """
    And STDOUT should contain:
      """
      password: secretpassword123
      """
    And STDOUT should contain:
      """
      api-key: myapikey456
      """
    And STDOUT should contain:
      """
      token: mytoken789
      """
    And STDOUT should contain:
      """
      wp test-sensitive --username='admin' --password='[REDACTED]' --api-key='[REDACTED]' --token='[REDACTED]'
      """

  Scenario: Flag prompt should accept Y for yes
    Given an empty directory
    And a cmd.php file:
      """
      <?php
      /**
       * Test that flag prompt accepts Y.
       *
       * ## OPTIONS
       *
       * [--flag]
       * : An optional flag
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'test-flag-y',
          function ( $_, $assoc_args ) {
              $flag_value = isset( $assoc_args['flag'] ) ? 'true' : 'false';
              WP_CLI::line( 'flag: ' . $flag_value );
          }
      );
      """
    And a yes-response file:
      """
      Y
      """
    And a wp-cli.yml file:
      """
      require:
        - cmd.php
      """

    When I run `wp test-flag-y --prompt < yes-response`
    Then STDOUT should contain:
      """
      wp test-flag-y --flag
      """
    And STDOUT should contain:
      """
      flag: true
      """

  Scenario: Assoc param with default should apply default on empty input
    Given an empty directory
    And a cmd.php file:
      """
      <?php
      /**
       * Test that default value is applied for assoc params.
       *
       * ## OPTIONS
       *
       * [--format=<format>]
       * : Output format
       * ---
       * default: table
       * options:
       *   - table
       *   - csv
       *   - json
       * ---
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'test-assoc-default',
          function ( $_, $assoc_args ) {
              WP_CLI::line( 'format: ' . $assoc_args['format'] );
          }
      );
      """
    And a empty-response file:
      """

      """
    And a wp-cli.yml file:
      """
      require:
        - cmd.php
      """

    When I run `wp test-assoc-default --prompt < empty-response`
    Then STDOUT should match #wp test-assoc-default --format='table'|wp test-assoc-default --format="table"#
    And STDOUT should contain:
      """
      format: table
      """

  Scenario: Positional arg with default should apply default on empty input
    Given an empty directory
    And a cmd.php file:
      """
      <?php
      /**
       * Test that default value is applied for positional args.
       *
       * ## OPTIONS
       *
       * [<name>]
       * : The name
       * ---
       * default: World
       * ---
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'test-positional-default',
          function ( $args, $_ ) {
              $name = isset( $args[0] ) ? $args[0] : 'Nobody';
              WP_CLI::line( 'Hello ' . $name );
          }
      );
      """
    And a empty-response file:
      """

      """
    And a wp-cli.yml file:
      """
      require:
        - cmd.php
      """

    When I run `wp test-positional-default --prompt < empty-response`
    Then STDOUT should match /wp test-positional-default ["\']World["\']/
    And STDOUT should contain:
      """
      Hello World
      """

  Scenario: Prompt should display argument descriptions
    Given an empty directory
    And a cmd.php file:
      """
      <?php
      /**
       * Test command with descriptions.
       *
       * ## OPTIONS
       *
       * <name>
       * : The name of the item.
       *
       * [--type=<type>]
       * : The type of the item.
       *
       * [--enabled]
       * : Whether the item is enabled.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'test-desc',
          function ( $args, $assoc_args ) {
              WP_CLI::line( 'name: ' . ( isset( $args[0] ) ? $args[0] : 'none' ) );
              WP_CLI::line( 'type: ' . ( isset( $assoc_args['type'] ) ? $assoc_args['type'] : 'none' ) );
              WP_CLI::line( 'enabled: ' . ( isset( $assoc_args['enabled'] ) ? 'yes' : 'no' ) );
          }
      );
      """
    And a value-file file:
      """
      test-item
      special
      Y
      """
    And a wp-cli.yml file:
      """
      require:
        - cmd.php
      """

    When I run `wp test-desc --prompt < value-file`
    Then STDERR should be empty
    And STDOUT should contain:
      """
      name: test-item
      """
    And STDOUT should contain:
      """
      type: special
      """
    And STDOUT should contain:
      """
      enabled: yes
      """

  Scenario: Invoking a subcommand with options does not load Mustache
    Given an empty directory
    And a cmd.php file:
      """
      <?php
      /**
       * Check whether Mustache was loaded during subcommand invocation.
       *
       * ## OPTIONS
       *
       * [--format=<format>]
       * : Output format.
       * ---
       * default: table
       * options:
       *   - table
       *   - json
       * ---
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'check-mustache',
          function ( $args, $assoc_args ) {
              WP_CLI::line( 'format=' . $assoc_args['format'] );
              WP_CLI::line( 'mustache_loaded=' . ( class_exists( 'Mustache_Engine', false ) || class_exists( 'Mustache\\Engine', false ) ? 'yes' : 'no' ) );
          }
      );
      """
    And a wp-cli.yml file:
      """
      require:
        - cmd.php
      """

    When I run `wp check-mustache`
    Then STDERR should be empty
    And STDOUT should be:
      """
      format=table
      mustache_loaded=no
      """

  Scenario: Nested in-process command during --prompt does not log an extra command line
    Given an empty directory
    And a cmd.php file:
      """
      <?php
      /**
       * Inner command.
       *
       * ## OPTIONS
       *
       * <value>
       * : Value to echo.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'nested-inner',
          function ( $args ) {
              WP_CLI::line( 'inner:' . $args[0] );
          }
      );

      /**
       * Outer command that invokes nested-inner in-process.
       *
       * ## OPTIONS
       *
       * <value>
       * : Value to pass through.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'nested-outer',
          function ( $args ) {
              $out = WP_CLI::runcommand(
                  'nested-inner ' . escapeshellarg( $args[0] ),
                  [
                      'launch' => false,
                      'return' => true,
                  ]
              );
              WP_CLI::line( 'captured:' . $out );
          }
      );
      """
    And a value-file file:
      """
      hello
      """
    And a wp-cli.yml file:
      """
      require:
        - cmd.php
      """

    When I run `wp nested-outer --prompt < value-file`
    Then STDERR should be empty
    And STDOUT should contain:
      """
      captured:inner:hello
      """
    And STDOUT should not contain:
      """
      wp nested-inner
      """
