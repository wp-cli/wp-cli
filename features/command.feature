Feature: WP-CLI Commands

  Scenario: Registered WP-CLI commands
    Given an empty directory

    When I run `wp help --help`
    Then STDOUT should contain:
      """
      wp help [<command>...]
      """

  Scenario: Invalid class is specified for a command
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php

      WP_CLI::add_command( 'command example', 'Non_Existent_Class' );
      """

    When I try `wp --require=custom-cmd.php help`
    Then the return code should be 1
    And STDERR should contain:
      """
      Callable "Non_Existent_Class" does not exist, and cannot be registered as `wp command example`.
      """

  Scenario: Invalid subcommand of valid command
    Given an empty directory
    And a session_no file:
      """
      n
      """
    And a session_yes file:
      """
      y
      """
    And a custom-cmd.php file:
      """
      <?php
      /**
       * @when before_wp_load
       */
      class Custom_Command_Class extends WP_CLI_Command {

          public function valid() {
              WP_CLI::success( 'Hello world' );
          }
      }
      WP_CLI::add_command( 'command', 'Custom_Command_Class' );
      """

    When I try `WP_CLI_AUTOCORRECT=confirm wp --require=custom-cmd.php command invalid < session_no`
    Then STDERR should contain:
      """
      Warning: 'invalid' is not a registered subcommand of 'command'. See 'wp help command' for available subcommands.
      """

  Scenario: Use a closure as a command
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      /**
       * My awesome closure command
       *
       * <message>
       * : An awesome message to display
       *
       * @when before_wp_load
       */
      $foo = function ( $args ) {
          WP_CLI::success( $args[0] );
      };
      WP_CLI::add_command( 'foo', $foo );
      """

    When I run `wp --require=custom-cmd.php help`
    Then STDOUT should contain:
      """
      foo
      """

    When I run `wp --require=custom-cmd.php help foo`
    Then STDOUT should contain:
      """
      My awesome closure command
      """

    When I try `wp --require=custom-cmd.php foo bar --burrito`
    Then STDERR should contain:
      """
      unknown --burrito parameter
      """

    When I run `wp --require=custom-cmd.php foo bar`
    Then STDOUT should contain:
      """
      Success: bar
      """

  Scenario: Use a function as a command
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      /**
       * My awesome function command
       *
       * <message>
       * : An awesome message to display
       *
       * @when before_wp_load
       */
      function foo( $args ) {
          WP_CLI::success( $args[0] );
      }
      WP_CLI::add_command( 'foo', 'foo' );
      """

    When I run `wp --require=custom-cmd.php help`
    Then STDOUT should contain:
      """
      foo
      """

    When I run `wp --require=custom-cmd.php help foo`
    Then STDOUT should contain:
      """
      My awesome function command
      """

    When I try `wp --require=custom-cmd.php foo bar --burrito`
    Then STDERR should contain:
      """
      unknown --burrito parameter
      """

    When I run `wp --require=custom-cmd.php foo bar`
    Then STDOUT should contain:
      """
      Success: bar
      """

  Scenario: Use a class method as a command
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      class Foo_Class extends WP_CLI_Command {
          private $prefix;
          public function __construct( $prefix ) {
              $this->prefix = $prefix;
          }
          /**
           * My awesome class method command
           *
           * <message>
           * : An awesome message to display
           *
           * @when before_wp_load
           */
          public function foo( $args ) {
              WP_CLI::success( $this->prefix . ':' . $args[0] );
          }
      }
      $foo = new Foo_Class( 'boo' );
      WP_CLI::add_command( 'foo', array( $foo, 'foo' ) );
      """

    When I run `wp --require=custom-cmd.php help`
    Then STDOUT should contain:
      """
      foo
      """

    When I run `wp --require=custom-cmd.php help foo`
    Then STDOUT should contain:
      """
      My awesome class method command
      """

    When I try `wp --require=custom-cmd.php foo bar --burrito`
    Then STDERR should contain:
      """
      unknown --burrito parameter
      """

    When I run `wp --require=custom-cmd.php foo bar`
    Then STDOUT should contain:
      """
      Success: boo:bar
      """

  Scenario: Use a class method as a command
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      class Foo_Class extends WP_CLI_Command {
          /**
           * My awesome class method command
           *
           * <message>
           * : An awesome message to display
           *
           * @when before_wp_load
           */
          public function foo( $args ) {
              WP_CLI::success( $args[0] );
          }
      }
      WP_CLI::add_command( 'foo', array( 'Foo_Class', 'foo' ) );
      """

    When I run `wp --require=custom-cmd.php help`
    Then STDOUT should contain:
      """
      foo
      """

    When I run `wp --require=custom-cmd.php help foo`
    Then STDOUT should contain:
      """
      My awesome class method command
      """

    When I try `wp --require=custom-cmd.php foo bar --burrito`
    Then STDERR should contain:
      """
      unknown --burrito parameter
      """

    When I run `wp --require=custom-cmd.php foo bar`
    Then STDOUT should contain:
      """
      Success: bar
      """

  Scenario: Use class with __invoke() passed as object
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      class Foo_Class {
          private $message;
          public function __construct( $message ) {
              $this->message = $message;
          }

          /**
           * My awesome class method command
           *
           * @when before_wp_load
           */
          public function __invoke( $args ) {
              WP_CLI::success( $this->message );
          }
      }
      $foo = new Foo_Class( 'bar' );
      WP_CLI::add_command( 'instantiated-command', $foo );
      """

    When I run `wp --require=custom-cmd.php instantiated-command`
    Then STDOUT should contain:
      """
      bar
      """
    And STDERR should be empty

  Scenario: Use an invalid class method as a command
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      class Foo_Class extends WP_CLI_Command {
          /**
           * My awesome class method command
           *
           * <message>
           * : An awesome message to display
           *
           * @when before_wp_load
           */
          public function foo( $args ) {
              WP_CLI::success( $args[0] );
          }
      }
      $foo = new Foo_Class();
      WP_CLI::add_command( 'bar', array( $foo, 'bar' ) );
      """

    When I try `wp --require=custom-cmd.php bar`
    Then STDERR should contain:
      """
      Error: Callable ["Foo_Class","bar"] does not exist, and cannot be registered as `wp bar`.
      """

  Scenario: Register a synopsis for a given command
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      function foo( $args, $assoc_args ) {
          $message = array_shift( $args );
          WP_CLI::log( 'Message is: ' . $message );
          WP_CLI::success( $assoc_args['meal'] );
      }
      WP_CLI::add_command(
          'foo',
          'foo',
          array(
              'shortdesc' => 'My awesome function command',
              'when'      => 'before_wp_load',
              'synopsis'  => array(
                  array(
                      'type'        => 'positional',
                      'name'        => 'message',
                      'description' => 'An awesome message to display',
                      'optional'    => false,
                      'options'     => array( 'hello', 'goodbye' ),
                  ),
                  array(
                      'type'        => 'assoc',
                      'name'        => 'apple',
                      'description' => 'A type of fruit.',
                      'optional'    => false,
                  ),
                  array(
                      'type'        => 'assoc',
                      'name'        => 'meal',
                      'description' => 'A type of meal.',
                      'optional'    => true,
                      'default'     => 'breakfast',
                      'options'     => array( 'breakfast', 'lunch', 'dinner' ),
                  ),
              ),
          )
      );
      """
    And a wp-cli.yml file:
      """
      require:
        - custom-cmd.php
      """

    When I try `wp foo`
    Then STDOUT should contain:
      """
      usage: wp foo <message> --apple=<apple> [--meal=<meal>]
      """
    And STDERR should be empty
    And the return code should be 1

    When I run `wp help foo`
    Then STDOUT should contain:
      """
      My awesome function command
      """
    And STDOUT should contain:
      """
      SYNOPSIS
      """
    And STDOUT should contain:
      """
      wp foo <message> --apple=<apple> [--meal=<meal>]
      """
    And STDOUT should contain:
      """
      OPTIONS
      """
    And STDOUT should contain:
      """
      <message>
          An awesome message to display
          ---
          options:
            - hello
            - goodbye
          ---
      """
    And STDOUT should contain:
      """
      [--meal=<meal>]
          A type of meal.
          ---
          default: breakfast
          options:
            - breakfast
            - lunch
            - dinner
          ---
      """

    When I try `wp foo nana --apple=fuji`
    Then STDERR should contain:
      """
      Error: Invalid value specified for positional arg.
      """

    When I try `wp foo hello --apple=fuji --meal=snack`
    Then STDERR should contain:
      """
      Invalid value specified for 'meal' (A type of meal.)
      """

    When I try `wp foo hello --apple=fuji --meal=breakfast,lunch,dinner`
    Then STDERR should be empty

    When I try `wp foo hello --apple=fuji --meal=breakfast,snack,dinner`
    Then STDERR should contain:
      """
      Invalid value specified for 'meal' (A type of meal.)
      """

    When I run `wp foo hello --apple=fuji`
    Then STDOUT should be:
      """
      Message is: hello
      Success: breakfast
      """

    When I run `wp foo hello --apple=fuji --meal=dinner`
    Then STDOUT should be:
      """
      Message is: hello
      Success: dinner
      """

  Scenario: Register a synopsis that supports multiple positional arguments
    Given an empty directory
    And a test-cmd.php file:
      """
      <?php
      WP_CLI::add_command(
          'foo',
          function ( $args ) {
              WP_CLI::log( (string) count( $args ) );
          },
          array(
              'when'     => 'before_wp_load',
              'synopsis' => array(
                  array(
                      'type'      => 'positional',
                      'name'      => 'arg',
                      'repeating' => true,
                  ),
              ),
          )
      );
      """
    And a wp-cli.yml file:
      """
      require:
        - test-cmd.php
      """

    When I run `wp foo bar`
    Then STDOUT should be:
      """
      1
      """

    When I run `wp foo bar burrito`
    Then STDOUT should be:
      """
      2
      """

  Scenario: Register a synopsis that requires a flag
    Given an empty directory
    And a test-cmd.php file:
      """
      <?php
      WP_CLI::add_command(
          'foo',
          function ( $_, $assoc_args ) {
              WP_CLI::log( \WP_CLI\Utils\get_flag_value( $assoc_args, 'honk' ) ? 'honked' : 'nohonk' );
          },
          array(
              'when'     => 'before_wp_load',
              'synopsis' => array(
                  array(
                      'type'     => 'flag',
                      'name'     => 'honk',
                      'optional' => true,
                  ),
              ),
          )
      );
      """
    And a wp-cli.yml file:
      """
      require:
        - test-cmd.php
      """

    When I run `wp foo`
    Then STDOUT should be:
      """
      nohonk
      """

    When I run `wp foo --honk`
    Then STDOUT should be:
      """
      honked
      """

    When I run `wp foo --honk=1`
    Then STDOUT should be:
      """
      honked
      """

    When I run `wp foo --no-honk`
    Then STDOUT should be:
      """
      nohonk
      """

    When I run `wp foo --honk=0`
    Then STDOUT should be:
      """
      nohonk
      """

    # Note treats "false" as true.
    When I run `wp foo --honk=false`
    Then STDOUT should be:
      """
      honked
      """

  Scenario: Register a longdesc for a given command
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      function foo() {
          WP_CLI::success( 'Command run.' );
      }
      WP_CLI::add_command(
          'foo',
          'foo',
          array(
              'shortdesc' => 'My awesome function command',
              'when'      => 'before_wp_load',
              'longdesc'  => '## EXAMPLES' . PHP_EOL . PHP_EOL . '  # Run the custom foo command',
          )
      );
      """
    And a wp-cli.yml file:
      """
      require:
        - custom-cmd.php
      """

    When I run `wp help foo`
    Then STDOUT should contain:
      """
      NAME

        wp foo

      DESCRIPTION

        My awesome function command

      SYNOPSIS

        wp foo 

      EXAMPLES

        # Run the custom foo command

      GLOBAL PARAMETERS

      """

    # With synopsis, appended.
    Given a hello-command.php file:
      """
      <?php
        $hello_command = function ( $args, $assoc_args ) {
            list( $name ) = $args;
            $type         = $assoc_args['type'];
            WP_CLI::$type( "Hello, $name!" );
          if ( isset( $assoc_args['honk'] ) ) {
              WP_CLI::log( 'Honk!' );
          }
        };
          WP_CLI::add_command(
              'example hello',
              $hello_command,
              array(
                  'shortdesc' => 'Prints a greeting.',
                  'synopsis'  => array(
                      array(
                          'type'        => 'positional',
                          'name'        => 'name',
                          'description' => 'Name of person to greet.',
                          'optional'    => false,
                          'repeating'   => false,
                      ),
                      array(
                          'type'     => 'assoc',
                          'name'     => 'type',
                          'optional' => true,
                          'default'  => 'success',
                          'options'  => array( 'success', 'error' ),
                      ),
                      array(
                          'type'     => 'flag',
                          'name'     => 'honk',
                          'optional' => true,
                      ),
                  ),
                  'when'      => 'after_wp_load',
                  'longdesc'  => "\r\n## EXAMPLES\n\n# Say hello to Newman\nwp example hello Newman\nSuccess: Hello, Newman!",
              )
          );
      """

    When I run `wp --require=hello-command.php help example hello`
    Then STDOUT should contain:
      """
      NAME

        wp example hello

      DESCRIPTION

        Prints a greeting.

      SYNOPSIS

        wp example hello <name> [--type=<type>] [--honk]

      OPTIONS

        <name>
          Name of person to greet.

        [--type=<type>]
        ---
        default: success
        options:
        - success
        - error
        ---

        [--honk]

      EXAMPLES

        # Say hello to Newman
        wp example hello Newman
        Success: Hello, Newman!

      GLOBAL PARAMETERS

      """

    Given a test-reordering.php file:
      """
      <?php
      WP_CLI::add_command(
          'test-reordering',
          function () { },
          [
              'shortdesc' => 'Test reordering of arguments.',
              'synopsis'  => [
                  [
                      'type'        => 'flag',
                      'name'        => 'my-flag',
                      'description' => 'Flag something',
                  ],
                  [
                      'type'        => 'assoc',
                      'name'        => 'my-assoc',
                      'description' => 'Assoc something',
                      'options'     => [ 'a', 'b', 'c' ],
                      'default'     => 'a',
                  ],
                  [
                      'type'        => 'positional',
                      'name'        => 'my-positional',
                      'description' => 'Positional something',
                      'optional'    => false,
                      'repeating'   => false,
                  ],
              ],
              'when'      => 'before_wp_load',
          ]
      );
      """

    When I run `wp --require=test-reordering.php help test-reordering`
    Then STDOUT should contain:
      """
      NAME

        wp test-reordering

      DESCRIPTION

        Test reordering of arguments.

      SYNOPSIS

        wp test-reordering <my-positional> --my-assoc=<my-assoc> --my-flag

      OPTIONS

        <my-positional>
          Positional something

        --my-assoc=<my-assoc>
          Assoc something
          ---
          default: a
          options:
            - a
            - b
            - c
          ---

        --my-flag
          Flag something
      """

  Scenario: Register a command with default and accepted arguments.
    Given an empty directory
    And a test-cmd.php file:
      """
      <?php
      /**
       * An amazing command for managing burritos.
       *
       * [<bar>]
       * : This is the bar argument.
       * ---
       * default: burrito
       * ---
       *
       * [<shop>...]
       * : This is where you buy burritos.
       * ---
       * options:
       *   - left_coast_siesta
       *   - cha cha cha
       * ---
       *
       * [--burrito=<burrito>]
       * : This is the burrito argument.
       * ---
       * options:
       *   - beans
       *   - veggies
       * ---
       *
       * @when before_wp_load
       */
      $foo = function ( $args, $assoc_args ) {
          $out = array(
              'bar'     => isset( $args[0] ) ? $args[0] : '',
              'shop'    => isset( $args[1] ) ? $args[1] : '',
              'burrito' => isset( $assoc_args['burrito'] ) ? $assoc_args['burrito'] : '',
          );
          WP_CLI::print_value( $out, array( 'format' => 'yaml' ) );
      };
      WP_CLI::add_command( 'foo', $foo );
      """

    When I run `wp --require=test-cmd.php foo --help`
    Then STDOUT should contain:
      """
      [<bar>]
          This is the bar argument.
          ---
          default: burrito
          ---
      """
    And STDOUT should contain:
      """
      [--burrito=<burrito>]
          This is the burrito argument.
          ---
          options:
            - beans
            - veggies
          ---
      """

    When I run `wp --require=test-cmd.php foo`
    Then STDOUT should be YAML containing:
      """
      bar: burrito
      shop:
      burrito:
      """
    And STDERR should be empty

    When I run `wp --require=test-cmd.php foo ""`
    Then STDOUT should be YAML containing:
      """
      bar:
      shop:
      burrito:
      """
    And STDERR should be empty

    When I run `wp --require=test-cmd.php foo apple --burrito=veggies`
    Then STDOUT should be YAML containing:
      """
      bar: apple
      shop:
      burrito: veggies
      """
    And STDERR should be empty

    When I try `wp --require=test-cmd.php foo apple --burrito=meat`
    Then STDERR should contain:
      """
      Error: Parameter errors:
       Invalid value specified for 'burrito' (This is the burrito argument.)
      """

    When I try `wp --require=test-cmd.php foo apple --burrito=""`
    Then STDERR should contain:
      """
      Error: Parameter errors:
       Invalid value specified for 'burrito' (This is the burrito argument.)
      """

    When I try `wp --require=test-cmd.php foo apple taco_del_mar`
    Then STDERR should contain:
      """
      Error: Invalid value specified for positional arg.
      """

    When I try `wp --require=test-cmd.php foo apple "cha cha cha" taco_del_mar`
    Then STDERR should contain:
      """
      Error: Invalid value specified for positional arg.
      """

    When I run `wp --require=test-cmd.php foo apple "cha cha cha"`
    Then STDOUT should be YAML containing:
      """
      bar: apple
      shop: cha cha cha
      burrito:
      """
    And STDERR should be empty

  Scenario: Register a command with default and accepted arguments, part two
    Given an empty directory
    And a test-cmd.php file:
      """
      <?php
      /**
       * An amazing command for managing burritos.
       *
       * [<burrito>]
       * : This is the bar argument.
       * ---
       * options:
       *   - beans
       *   - veggies
       * ---
       *
       * @when before_wp_load
       */
      $foo = function ( $args, $assoc_args ) {
          $out = array(
              'burrito' => isset( $args[0] ) ? $args[0] : '',
          );
          WP_CLI::print_value( $out, array( 'format' => 'yaml' ) );
      };
      WP_CLI::add_command( 'foo', $foo );
      """

    When I run `wp --require=test-cmd.php foo`
    Then STDOUT should be YAML containing:
      """
      burrito:
      """
    And STDERR should be empty

    When I run `wp --require=test-cmd.php foo beans`
    Then STDOUT should be YAML containing:
      """
      burrito: beans
      """
    And STDERR should be empty

    When I try `wp --require=test-cmd.php foo apple`
    Then STDERR should be:
      """
      Error: Invalid value specified for positional arg. Allowed values: beans, veggies.
      """

  Scenario: Removing a subcommand should remove it from the index
    Given an empty directory
    And a remove-comment.php file:
      """
      <?php
      WP_CLI::add_hook(
          'after_add_command:comment',
          function () {
              $command = WP_CLI::get_root_command();
              $command->remove_subcommand( 'comment' );
          }
      );
      """

    When I run `wp`
    Then STDOUT should contain:
      """
      Creates, updates, deletes, and moderates comments.
      """

    When I run `wp --require=remove-comment.php`
    Then STDOUT should not contain:
      """
      Creates, updates, deletes, and moderates comments.
      """

  Scenario: before_invoke should call subcommands
    Given an empty directory
    And a call-invoke.php file:
      """
      <?php
      /**
       * @when before_wp_load
       */
      $before_invoke      = function () {
          WP_CLI::success( 'Invoked' );
      };
      $before_invoke_args = array(
          'before_invoke' => function () {
              WP_CLI::success( 'before invoke' );
          },
          'after_invoke'  => function () {
              WP_CLI::success( 'after invoke' );
          },
      );
      WP_CLI::add_command( 'before invoke', $before_invoke, $before_invoke_args );
      WP_CLI::add_command( 'before-invoke', $before_invoke, $before_invoke_args );
      """

    When I run `wp --require=call-invoke.php before invoke`
    Then STDOUT should contain:
      """
      Success: before invoke
      Success: Invoked
      Success: after invoke
      """

    When I run `wp --require=call-invoke.php before-invoke`
    Then STDOUT should contain:
      """
      Success: before invoke
      Success: Invoked
      Success: after invoke
      """

  Scenario: Default arguments should respect wp-cli.yml
    Given a WP installation
    And a wp-cli.yml file:
      """
      post list:
        format: count
      """

    When I run `wp post list`
    Then STDOUT should be a number

  Scenario: Use class passed as object
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      class Foo_Class {
          private $message;
          public function __construct( $message ) {
              $this->message = $message;
          }

          /**
           * My awesome class method command
           *
           * @when before_wp_load
           */
          public function message( $args ) {
              WP_CLI::success( $this->message );
          }
      }
      $foo = new Foo_Class( 'bar' );
      WP_CLI::add_command( 'instantiated-command', $foo );
      """

    When I run `wp --require=custom-cmd.php instantiated-command message`
    Then STDOUT should contain:
      """
      bar
      """
    And STDERR should be empty

  Scenario: WP-CLI suggests matching commands when user entry contains typos
    Given a WP installation
    And a session_no file:
      """
      n
      """

    When I try `WP_CLI_AUTOCORRECT=confirm wp clu < session_no`
    Then STDERR should contain:
      """
      Warning: 'clu' is not a registered wp command
      """
    And STDOUT should contain:
      """
      Did you mean 'cli'? [y/n]
      """

    When I try `WP_CLI_AUTOCORRECT=confirm wp cli nfo < session_no`
    Then STDERR should contain:
      """
      Warning: 'nfo' is not a registered subcommand of 'cli'
      """
    And STDOUT should contain:
      """
      Did you mean 'info'? [y/n]
      """

    When I try `WP_CLI_AUTOCORRECT=confirm wp cli beyondlevenshteinthreshold`
    Then STDOUT should not contain:
      """
      Did you mean
      """

  Scenario: WP-CLI fails with an error on mistyped commands in non-interactive mode
    Given a WP installation
    And a piped_input file:
      """
      hello
      """

    When I try `wp clu`
    Then STDERR should contain:
      """
      Error: 'clu' is not a registered wp command
      """
    And STDERR should contain:
      """
      Did you mean 'cli'?
      """
    And STDOUT should be empty
    And the return code should be 1

    When I try `wp cli nfo`
    Then STDERR should contain:
      """
      Error: 'nfo' is not a registered subcommand of 'cli'
      """
    And STDERR should contain:
      """
      Did you mean 'info'?
      """
    And STDOUT should be empty
    And the return code should be 1

    When I try `wp clu < piped_input`
    Then STDERR should contain:
      """
      Error: 'clu' is not a registered wp command
      """
    And STDERR should contain:
      """
      Did you mean 'cli'?
      """
    And STDOUT should be empty
    And the return code should be 1

    Given a runcommand-typo.php file:
      """
      <?php
      WP_CLI::add_command(
          'runcommand-typo',
          function () {
              $result = WP_CLI::runcommand(
                  'clu',
                  array(
                      'launch'     => false,
                      'exit_error' => false,
                      'return'     => 'all',
                  )
              );
              WP_CLI::log( 'Return code: ' . $result->return_code );
              WP_CLI::log( 'Stdout empty: ' . ( '' === $result->stdout ? 'yes' : 'no' ) );
          },
          array( 'when' => 'before_wp_load' )
      );
      """

    When I run `wp --require=runcommand-typo.php runcommand-typo`
    Then STDOUT should contain:
      """
      Return code: 1
      Stdout empty: yes
      """

  Scenario: WP-CLI fails on a mistyped command when a forced suggestion prompt gets no answer
    Given a WP installation
    And I run `php -r "file_put_contents( 'empty_stdin', '' );"`
    And a session_no file:
      """
      n
      """

    When I try `WP_CLI_AUTOCORRECT=confirm wp clu < empty_stdin`
    Then STDERR should contain:
      """
      Warning: 'clu' is not a registered wp command
      """
    And STDOUT should contain:
      """
      Did you mean 'cli'? [y/n]
      """
    And STDOUT should not contain:
      """
      See 'wp help cli <command>' for more information on a specific command.
      """
    And the return code should be 1

    When I try `WP_CLI_AUTOCORRECT=prompt wp cli nfo < empty_stdin`
    Then STDOUT should contain:
      """
      Did you mean 'info'? [y/n]
      """
    And STDOUT should not contain:
      """
      WP-CLI version:
      """
    And the return code should be 1

    Given a runcommand-typo-confirm.php file:
      """
      <?php
      WP_CLI::add_command(
          'runcommand-typo-confirm',
          function () {
              $result = WP_CLI::runcommand(
                  'clu',
                  array(
                      'launch'     => false,
                      'exit_error' => false,
                      'return'     => 'all',
                  )
              );
              WP_CLI::log( 'Return code: ' . $result->return_code );
          },
          array( 'when' => 'before_wp_load' )
      );
      """

    When I try `WP_CLI_AUTOCORRECT=confirm wp --require=runcommand-typo-confirm.php runcommand-typo-confirm < empty_stdin`
    Then STDOUT should contain:
      """
      Return code: 1
      """

    When I try `WP_CLI_AUTOCORRECT=confirm wp --require=runcommand-typo-confirm.php runcommand-typo-confirm < session_no`
    Then STDOUT should contain:
      """
      Return code: 0
      """

  Scenario: WP-CLI optionally runs matching commands when user entry contains typos
    Given a WP installation
    And a session_yes file:
      """
      y
      """

    When I try `WP_CLI_AUTOCORRECT=confirm wp clu < session_yes`
    Then STDERR should contain:
      """
      Warning: 'clu' is not a registered wp command
      """
    And STDOUT should contain:
      """
      Did you mean 'cli'?
      """
    And STDOUT should contain:
      """
      See 'wp help cli <command>' for more information on a specific command.
      """

    When I try `WP_CLI_AUTOCORRECT=confirm wp cli nfo < session_yes`
    Then STDERR should contain:
      """
      Warning: 'nfo' is not a registered subcommand of 'cli'
      """
    And STDOUT should contain:
      """
      Did you mean 'info'?
      """
    And STDOUT should contain:
      """
      WP-CLI version:
      """

    When I try `wp cli beyondlevenshteinthreshold`
    Then STDERR should not contain:
      """
      Did you mean
      """

  Scenario: WP-CLI automatically runs matching commands when user entry contains typos
    Given a WP installation

    When I try `WP_CLI_AUTOCORRECT=1 wp clu`
    Then STDERR should not contain:
      """
      Warning: 'clu' is not a registered wp command
      """
    And STDOUT should not contain:
      """
      Did you mean 'cli'?
      """
    And STDOUT should contain:
      """
      See 'wp help cli <command>' for more information on a specific command.
      """

    When I try `WP_CLI_AUTOCORRECT=1 wp cli nfo`
    Then STDERR should not contain:
      """
      Warning: 'nfo' is not a registered subcommand of 'cli'
      """
    And STDOUT should not contain:
      """
      Did you mean 'info'?
      """
    And STDOUT should contain:
      """
      WP-CLI version:
      """

    When I try `WP_CLI_AUTOCORRECT=1 wp hel post mota`
    Then STDERR should not contain:
      """
      is not a registered wp command
      """
    And STDERR should not contain:
      """
      is not a registered subcommand
      """
    And STDOUT should not contain:
      """
      Did you mean
      """
    And STDOUT should contain:
      """
      SYNOPSIS
      """
    And STDOUT should contain:
      """
      wp post meta <command>
      """

    When I try `wp cli beyondlevenshteinthreshold`
    Then STDERR should not contain:
      """
      Did you mean
      """

  Scenario: WP-CLI runs a corrected command outside a WordPress installation
    Given an empty directory
    And a session_yes file:
      """
      y
      """

    When I try `WP_CLI_AUTOCORRECT=confirm wp clu < session_yes`
    Then STDOUT should contain:
      """
      Did you mean 'cli'? [y/n]
      """
    And STDOUT should contain:
      """
      See 'wp help cli <command>' for more information on a specific command.
      """
    And the return code should be 0

    When I run `WP_CLI_AUTOCORRECT=1 wp clii version`
    Then STDOUT should contain:
      """
      WP-CLI
      """

    When I run `WP_CLI_AUTOCORRECT=1 wp hep`
    Then STDOUT should contain:
      """
      Manage WordPress through the command-line.
      """

    When I try `WP_CLI_AUTOCORRECT=1 wp pluign list`
    Then STDERR should contain:
      """
      Error: This does not seem to be a WordPress installation.
      """
    And the return code should be 1

  Scenario: WP-CLI runs a corrected command in WordPress files without a wp-config.php
    Given an empty directory
    And WP files

    When I run `WP_CLI_AUTOCORRECT=1 wp conifg create --dbname=wordpress --dbuser=wordpress --skip-check`
    Then STDOUT should contain:
      """
      Success: Generated 'wp-config.php' file.
      """

  Scenario: WP-CLI preserves positional arguments when autocorrecting commands and subcommands
    Given a WP installation
    And a wp-cli.yml file:
      """
      @test:
        user: admin
      """

    When I try `WP_CLI_AUTOCORRECT=1 wp cli has-comman cli`
    Then the return code should be 0

    When I try `WP_CLI_AUTOCORRECT=1 wp clii has-command cli`
    Then the return code should be 0

    When I try `WP_CLI_AUTOCORRECT=1 wp cli alias gte @test`
    Then STDOUT should contain:
      """
      user: admin
      """
    And the return code should be 0

    When I try `WP_CLI_AUTOCORRECT=1 wp cli alias ad @added --set-user=editor --config=project`
    Then STDOUT should contain:
      """
      Success: Added 'added' alias.
      """
    And the return code should be 0

    When I try `WP_CLI_AUTOCORRECT=1 wp clii invalid-subcmd`
    Then STDOUT should contain:
      """
      See 'wp help cli <command>' for more information on a specific command.
      """
    And the return code should be 0

  Scenario: WP-CLI preserves positional arguments when autocorrecting outside a WordPress installation
    Given an empty directory
    And a wp-cli.yml file:
      """
      @test:
        user: admin
      """

    When I run `WP_CLI_AUTOCORRECT=1 wp clii alias get @test`
    Then STDOUT should contain:
      """
      user: admin
      """

    When I run `WP_CLI_AUTOCORRECT=1 wp cli alias gte @test`
    Then STDOUT should contain:
      """
      user: admin
      """

    When I run `WP_CLI_AUTOCORRECT=1 wp clii alias gte @test`
    Then STDOUT should contain:
      """
      user: admin
      """

  Scenario: WP-CLI shows a hint for a command that is not registered
    Given a WP installation
    And a hint.php file:
      """
      <?php
      WP_CLI::add_hook(
          'unregistered_command_hint',
          function ( $hint, $command ) {
              if ( 'ftpdeploy' === $command ) {
                  return "The 'ftpdeploy' command is provided by the wp-cli/ftpdeploy-command package.";
              }

              if ( 'cli ftpdeploy' === $command ) {
                  return "The 'cli ftpdeploy' subcommand is provided by the wp-cli/ftpdeploy-command package.";
              }

              return $hint;
          }
      );
      """

    When I try `wp --require=hint.php ftpdeploy`
    Then STDERR should contain:
      """
      Error: 'ftpdeploy' is not a registered wp command. See 'wp help' for available commands.
      The 'ftpdeploy' command is provided by the wp-cli/ftpdeploy-command package.
      """
    And the return code should be 1

    When I try `wp --require=hint.php cli ftpdeploy`
    Then STDERR should contain:
      """
      Error: 'ftpdeploy' is not a registered subcommand of 'cli'. See 'wp help cli' for available subcommands.
      The 'cli ftpdeploy' subcommand is provided by the wp-cli/ftpdeploy-command package.
      """
    And the return code should be 1

    When I try `wp --require=hint.php nonexistent`
    Then STDERR should contain:
      """
      Error: 'nonexistent' is not a registered wp command. See 'wp help' for available commands.
      """
    And STDERR should not contain:
      """
      ftpdeploy-command
      """
    And the return code should be 1

  Scenario: WP-CLI shows the hint after the suggestion for a command that is not registered
    Given a WP installation
    And a hint.php file:
      """
      <?php
      WP_CLI::add_hook(
          'unregistered_command_hint',
          function ( $hint, $command ) {
              if ( 'category' === $command ) {
                  return "The 'category' command is provided by the acme/category-command package.";
              }

              return $hint;
          }
      );
      """

    When I try `wp --require=hint.php category list`
    Then STDERR should contain:
      """
      Error: 'category' is not a registered wp command. See 'wp help' for available commands.
      Did you mean 'wp term <command>'?
      The 'category' command is provided by the acme/category-command package.
      """
    And the return code should be 1

  Scenario: WP-CLI suggests matching parameters when user entry contains typos
    Given an empty directory

    When I try `wp cli info --quie`
    Then STDERR should contain:
      """
      Did you mean '--quiet'?
      """

    When I try `wp cli info --forma=json`
    Then STDERR should contain:
      """
      Did you mean '--format'?
      """

  Scenario: Adding a command can be aborted through the hooks system
    Given an empty directory
    And a abort-add-command.php file:
      """
      <?php
      WP_CLI::add_hook(
          'before_add_command:test-command-2',
          function ( $addition ) {
              $addition->abort( 'Testing hooks.' );
          }
      );

      WP_CLI::add_command( 'test-command-1', function () {} );
      WP_CLI::add_command( 'test-command-2', function () {} );
      """

    When I try `wp --require=abort-add-command.php`
    Then STDOUT should contain:
      """
      test-command-1
      """
    And STDOUT should contain:
      """
      test-command-2
      """
    And STDOUT should contain:
      """
      Testing hooks.
      """
    And STDERR should be:
      """
      Warning: Aborting the addition of the command 'test-command-2' with reason: Testing hooks..
      """
    And the return code should be 0

  Scenario: Adding a command can depend on a previous command having been added before
    Given an empty directory
    And a add-dependent-command.php file:
      """
      <?php
      class TestCommand {
      }

      WP_CLI::add_hook(
          'after_add_command:test-command',
          function () {
              WP_CLI::add_command( 'test-command sub-command', function () {} );
          }
      );

      WP_CLI::add_command( 'test-command', 'TestCommand' );
      """

    When I run `wp --require=add-dependent-command.php`
    Then STDOUT should contain:
      """
      test-command
      """

    When I run `wp --require=add-dependent-command.php help test-command`
    Then STDOUT should contain:
      """
      sub-command
      """

  Scenario: Command additions can be deferred until their parent is added
    Given an empty directory
    And a add-deferred-command.php file:
      """
      <?php
      class TestCommand {
      }

      WP_CLI::add_command( 'test-command sub-command', function () {} );

      WP_CLI::add_command( 'test-command', 'TestCommand' );
      """

    When I run `wp --require=add-deferred-command.php`
    Then STDOUT should contain:
      """
      test-command
      """

    When I run `wp --require=add-deferred-command.php help test-command`
    Then STDOUT should contain:
      """
      sub-command
      """

  Scenario: Command additions should work as plugins
    Given a WP installation
    And a wp-content/plugins/test-cli/command.php file:
      """
      <?php
      // Plugin Name: Test CLI Help

      class TestCommand {
      }

      function test_function() {
          \WP_CLI::success( 'unknown-parent child-command' );
      }

      WP_CLI::add_command( 'unknown-parent child-command', 'test_function' );

      WP_CLI::add_command(
          'test-command sub-command',
          function () {
              \WP_CLI::success( 'test-command sub-command' );
          }
      );

      WP_CLI::add_command( 'test-command', 'TestCommand' );
      """
    And I run `wp plugin activate test-cli`

    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `wp`
    Then STDOUT should contain:
      """
      test-command
      """

    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `wp help test-command`
    Then STDOUT should contain:
      """
      sub-command
      """

    When I run `wp test-command sub-command`
    Then STDOUT should contain:
      """
      Success: test-command sub-command
      """

    When I run `wp unknown-parent child-command`
    Then STDOUT should contain:
      """
      Success: unknown-parent child-command
      """

  Scenario: Command additions should work as must-use plugins
    Given a WP installation
    And a wp-content/mu-plugins/test-cli.php file:
      """
      <?php
      // Plugin Name: Test CLI Help

      class TestCommand {
      }

      function test_function() {
          \WP_CLI::success( 'unknown-parent child-command' );
      }

      WP_CLI::add_command( 'unknown-parent child-command', 'test_function' );

      WP_CLI::add_command(
          'test-command sub-command',
          function () {
              \WP_CLI::success( 'test-command sub-command' );
          }
      );

      WP_CLI::add_command( 'test-command', 'TestCommand' );
      """

    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `wp`
    Then STDOUT should contain:
      """
      test-command
      """

    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `wp help test-command`
    Then STDOUT should contain:
      """
      sub-command
      """

    When I run `wp test-command sub-command`
    Then STDOUT should contain:
      """
      Success: test-command sub-command
      """

    When I run `wp unknown-parent child-command`
    Then STDOUT should contain:
      """
      Success: unknown-parent child-command
      """

  Scenario: Command additions should work when registered on after_wp_load
    Given a WP installation
    And a wp-content/mu-plugins/test-cli.php file:
      """
      <?php
      // Plugin Name: Test CLI Help

      class TestCommand {
      }

      function test_function() {
          \WP_CLI::success( 'unknown-parent child-command' );
      }

      WP_CLI::add_hook(
          'after_wp_load',
          function () {
              WP_CLI::add_command( 'unknown-parent child-command', 'test_function' );

              WP_CLI::add_command(
                  'test-command sub-command',
                  function () {
                      \WP_CLI::success( 'test-command sub-command' );
                  }
              );

              WP_CLI::add_command( 'test-command', 'TestCommand' );
          }
      );
      """

    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `wp`
    Then STDOUT should contain:
      """
      test-command
      """

    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `wp help test-command`
    Then STDOUT should contain:
      """
      sub-command
      """

    When I run `wp test-command sub-command`
    Then STDOUT should contain:
      """
      Success: test-command sub-command
      """

    When I run `wp unknown-parent child-command`
    Then STDOUT should contain:
      """
      Success: unknown-parent child-command
      """

  Scenario: The command should fire on `after_wp_load`
    Given a WP installation
    And a custom-cmd.php file:
      """
      <?php
      /**
       * @when before_wp_load
       */
      class Custom_Command_Class extends WP_CLI_Command {
          /**
           * @when after_wp_load
           */
          public function after_wp_load() {
              var_dump( function_exists( 'home_url' ) );
          }
          public function before_wp_load() {
              var_dump( function_exists( 'home_url' ) );
          }
      }
      WP_CLI::add_command( 'command', 'Custom_Command_Class' );
      """
    And a wp-cli.yml file:
      """
      require:
        - custom-cmd.php
      """

    When I run `wp command after_wp_load`
    Then STDOUT should contain:
      """
      bool(true)
      """
    And the return code should be 0

    When I run `wp command before_wp_load`
    Then STDOUT should contain:
      """
      bool(false)
      """
    And the return code should be 0

    When I try `wp command after_wp_load --path=/tmp`
    Then STDERR should contain:
      """
      Error: This does not seem to be a WordPress installation.
      """
    And the return code should be 1

  Scenario: The command should fire on `before_wp_load`
    Given a WP installation
    And a custom-cmd.php file:
      """
      <?php
      /**
       * @when after_wp_load
       */
      class Custom_Command_Class extends WP_CLI_Command {
          /**
           * @when before_wp_load
           */
          public function before_wp_load() {
              var_dump( function_exists( 'home_url' ) );
          }

          public function after_wp_load() {
              var_dump( function_exists( 'home_url' ) );
          }
      }
      WP_CLI::add_command( 'command', 'Custom_Command_Class' );
      """
    And a wp-cli.yml file:
      """
      require:
        - custom-cmd.php
      """

    When I run `wp command before_wp_load`
    Then STDERR should be empty
    And STDOUT should contain:
      """
      bool(false)
      """
    And the return code should be 0

    When I run `wp command after_wp_load`
    Then STDERR should be empty
    And STDOUT should contain:
      """
      bool(true)
      """
    And the return code should be 0

  Scenario: Command hook should fires as expected on __invoke()
    Given a WP installation
    And a custom-cmd.php file:
      """
      <?php
      /**
       * @when before_wp_load
       */
      class Custom_Command_Class extends WP_CLI_Command {
          /**
           * @when after_wp_load
           */
          public function __invoke() {
              var_dump( function_exists( 'home_url' ) );
          }
      }
      WP_CLI::add_command( 'command', 'Custom_Command_Class' );
      """
    And a wp-cli.yml file:
      """
      require:
        - custom-cmd.php
      """

    When I run `wp command`
    Then STDOUT should contain:
      """
      bool(true)
      """
    And the return code should be 0

    When I try `wp command --path=/tmp`
    Then STDERR should contain:
      """
      Error: This does not seem to be a WordPress installation.
      """
    And the return code should be 1

  Scenario: Command namespaces can be added and are shown in help
    Given an empty directory
    And a command-namespace.php file:
      """
      <?php
      /**
       * My Command Namespace Description.
       */
      class My_Command_Namespace extends \WP_CLI\Dispatcher\CommandNamespace {}
      WP_CLI::add_command( 'my-namespaced-command', 'My_Command_Namespace' );
      """

    When I run `wp help --require=command-namespace.php`
    Then STDOUT should contain:
      """
      my-namespaced-command
      """
    And STDOUT should contain:
      """
      My Command Namespace Description.
      """
    And STDERR should be empty

  Scenario: Command namespaces are only added when the command does not exist
    Given an empty directory
    And a command-namespace.php file:
      """
      <?php
      /**
       * My Actual Namespaced Command.
       */
      class My_Namespaced_Command extends WP_CLI_Command {}
      WP_CLI::add_command( 'my-namespaced-command', 'My_Namespaced_Command' );

      /**
       * My Command Namespace Description.
       */
      class My_Command_Namespace extends \WP_CLI\Dispatcher\CommandNamespace {}
      WP_CLI::add_command( 'my-namespaced-command', 'My_Command_Namespace' );
      """

    When I run `wp help --require=command-namespace.php`
    Then STDOUT should contain:
      """
      my-namespaced-command
      """
    And STDOUT should contain:
      """
      My Actual Namespaced Command.
      """
    And STDERR should be empty

  Scenario: Command namespaces are replaced by commands of the same name
    Given an empty directory
    And a command-namespace.php file:
      """
      <?php
      /**
       * My Command Namespace Description.
       */
      class My_Command_Namespace extends \WP_CLI\Dispatcher\CommandNamespace {}
      WP_CLI::add_command( 'my-namespaced-command', 'My_Command_Namespace' );

      /**
       * My Actual Namespaced Command.
       */
      class My_Namespaced_Command extends WP_CLI_Command {}
      WP_CLI::add_command( 'my-namespaced-command', 'My_Namespaced_Command' );
      """

    When I run `wp help --require=command-namespace.php`
    Then STDOUT should contain:
      """
      my-namespaced-command
      """
    And STDOUT should contain:
      """
      My Actual Namespaced Command.
      """
    And STDERR should be empty

  Scenario: Empty command namespaces show a notice when invoked
    Given an empty directory
    And a command-namespace.php file:
      """
      <?php
      /**
       * My Command Namespace Description.
       */
      class My_Command_Namespace extends \WP_CLI\Dispatcher\CommandNamespace {}
      WP_CLI::add_command( 'my-namespaced-command', 'My_Command_Namespace' );
      """

    When I run `wp --require=command-namespace.php my-namespaced-command`
    Then STDOUT should contain:
      """
      The namespace my-namespaced-command does not contain any usable commands in the current context.
      """
    And STDERR should be empty

  Scenario: Debug output differentiates between commands and namespaces
    Given an empty directory
    And a command-and-namespace.php file:
      """
      <?php
      /**
       * My Command Namespace Description.
       */
      class My_Command_Namespace extends \WP_CLI\Dispatcher\CommandNamespace {}

      /**
       * My Actual Command.
       */
      class My_Actual_Command extends WP_CLI_Command {
          public function test() {}
      }

      WP_CLI::add_command( 'my-namespace', 'My_Command_Namespace' );
      WP_CLI::add_command( 'my-command', 'My_Actual_Command' );
      """

    When I run `wp --debug --require=command-and-namespace.php help 2>&1`
    Then STDOUT should contain:
      """
      Adding namespace: my-namespace
      """
    And STDOUT should contain:
      """
      Adding command: my-command
      """

  Scenario: Late-registered command should appear in command usage
    Given a WP installation
    And a test-cmd.php file:
      """
      <?php
      WP_CLI::add_wp_hook(
          'plugins_loaded',
          function () {
              WP_CLI::add_command( 'core custom-subcommand', function () {} );
          }
      );
      """
    And a wp-cli.yml file:
      """
      require:
        - test-cmd.php
      """

    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `wp help core`
    Then STDOUT should contain:
      """
      custom-subcommand
      """

    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `wp core`
    Then STDOUT should contain:
      """
      usage:
      """
    And STDOUT should contain:
      """
      core update
      """
    And STDOUT should contain:
      """
      core custom-subcommand
      """

  Scenario: An activated plugin should successfully add custom commands when hooked on the cli_init action
    Given a WP installation
    And a wp-content/plugins/custom-command/custom-cmd.php file:
      """
      <?php
      // Plugin Name: Custom Command

      add_action(
          'cli_init',
          function () {
              WP_CLI::add_command( 'custom', function () {} );
          }
      );
      """
    And I run `wp plugin activate custom-command`
    # TODO: Throwing deprecations with PHP 8.1+ and WP < 5.9
    When I try `wp custom --help`
    Then STDOUT should contain:
      """
      wp custom
      """

  Scenario: subcommand alias should respect @when definition
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      class Test_Command {
          /**
           * test
           *
           * @alias bar
           *
           * @when before_wp_load
           *
           */
          public function foo( $args, $assoc_args ) {
              echo 'Hello' . PHP_EOL;
          }
      }

      WP_CLI::add_command( 'test', Test_Command::class );
      """

    When I run `wp --require=custom-cmd.php test foo`
    Then STDOUT should contain:
      """
      Hello
      """

    When I run `wp --require=custom-cmd.php test bar`
    Then STDOUT should contain:
      """
      Hello
      """

  Scenario: Autocorrect should not suggest wrong commands for after_wp_load registered commands
    Given a WP installation
    And a wp-content/mu-plugins/test-cli.php file:
      """
      <?php
      // Plugin Name: Test CLI After Load

      add_action(
          'cli_init',
          function () {
              WP_CLI::add_command(
                  'afterload',
                  function () {
                      \WP_CLI::success( 'afterload command executed' );
                  }
              );
          }
      );
      """
    And a session_no file:
      """
      n
      """

    # The command should work when run correctly
    When I run `wp afterload`
    Then STDOUT should contain:
      """
      Success: afterload command executed
      """
    And the return code should be 0

    # Test with a typo - it should not suggest wrong alternatives
    # before WordPress loads. This is the regression we're fixing.
    When I try `WP_CLI_AUTOCORRECT=confirm wp afterloa < session_no`
    Then STDERR should contain:
      """
      Warning: 'afterloa' is not a registered wp command.
      """
    # It should suggest 'afterload' not other commands like 'post'
    And STDOUT should contain:
      """
      Did you mean 'afterload'?
      """

    # Test with autocorrect enabled
    When I try `WP_CLI_AUTOCORRECT=1 wp afterloa`
    Then STDOUT should contain:
      """
      Success: afterload command executed
      """
    And the return code should be 0

  @require-windows
  Scenario: Space-separated numeric arguments should be split on Windows
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      /**
       * Test command for space-separated arguments
       *
       * <ids>...
       * : One or more IDs
       *
       * @when before_wp_load
       */
      function test_ids_command( $args ) {
          WP_CLI::log( 'Number of arguments: ' . count( $args ) );
          foreach ( $args as $id ) {
              WP_CLI::log( 'ID: ' . $id );
          }
      }
      WP_CLI::add_command( 'test-ids', 'test_ids_command' );
      """

    When I run `wp --require=custom-cmd.php test-ids "123 456 789"`
    Then STDOUT should contain:
      """
      Number of arguments: 3
      """
    And STDOUT should contain:
      """
      ID: 123
      """
    And STDOUT should contain:
      """
      ID: 456
      """
    And STDOUT should contain:
      """
      ID: 789
      """

    When I run `wp --require=custom-cmd.php test-ids 123`
    Then STDOUT should contain:
      """
      Number of arguments: 1
      """
    And STDOUT should contain:
      """
      ID: 123
      """

    When I run `wp --require=custom-cmd.php test-ids "hello world"`
    Then STDOUT should contain:
      """
      Number of arguments: 1
      """
    And STDOUT should contain:
      """
      ID: hello world
      """

  Scenario: Warn when command overrides global argument
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      /**
       * My test command
       *
       * ## OPTIONS
       *
       * [--debug]
       * : Debug flag that conflicts with global
       *
       * @when before_wp_load
       */
      $foo = function ( $args, $assoc_args ) {
          WP_CLI::success( 'Command executed' );
      };
      WP_CLI::add_command( 'testcommand', $foo );
      """

    When I try `wp --require=custom-cmd.php help`
    Then STDERR should contain:
      """
      Warning: The `testcommand` command is registering an argument '--debug' that conflicts with a global argument of the same name.
      """

  Scenario: Warn when command overrides multiple global arguments
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      /**
       * My test command
       *
       * ## OPTIONS
       *
       * --user=<user>
       * : User argument that conflicts with global
       *
       * [--quiet]
       * : Quiet flag that conflicts with global
       *
       * @when before_wp_load
       */
      $foo = function ( $args, $assoc_args ) {
          WP_CLI::success( 'Command executed' );
      };
      WP_CLI::add_command( 'multiconflict', $foo );
      """

    When I try `wp --require=custom-cmd.php help`
    Then STDERR should contain:
      """
      Warning: The `multiconflict` command is registering an argument '--user' that conflicts with a global argument of the same name.
      """
    And STDERR should contain:
      """
      Warning: The `multiconflict` command is registering an argument '--quiet' that conflicts with a global argument of the same name.
      """

  Scenario: No warning when command uses non-conflicting arguments
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      /**
       * My test command
       *
       * ## OPTIONS
       *
       * [--custom]
       * : Custom flag that does not conflict
       *
       * @when before_wp_load
       */
      $foo = function ( $args, $assoc_args ) {
          WP_CLI::success( 'Command executed' );
      };
      WP_CLI::add_command( 'noconflict', $foo );
      """

    When I try `wp --require=custom-cmd.php help`
    Then STDERR should not contain:
      """
      Warning:
      """
    And STDOUT should contain:
      """
      noconflict
      """

  Scenario: Warn when class-based command methods override global arguments
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      /**
       * Test class-based command
       *
       * @when before_wp_load
       */
      class TestCommand {
          /**
           * Method with debug conflict
           *
           * ## OPTIONS
           *
           * [--debug]
           * : Debug flag that conflicts
           */
          public function with_debug( $args, $assoc_args ) {
              WP_CLI::success( 'Method executed' );
          }

          /**
           * Method with user conflict
           *
           * ## OPTIONS
           *
           * --user=<user>
           * : User argument that conflicts
           */
          public function with_user( $args, $assoc_args ) {
              WP_CLI::success( 'Method executed' );
          }

          /**
           * Method with no conflicts
           *
           * ## OPTIONS
           *
           * [--custom]
           * : Custom flag
           */
          public function clean( $args, $assoc_args ) {
              WP_CLI::success( 'Method executed' );
          }
      }
      WP_CLI::add_command( 'testcmd', 'TestCommand' );
      """

    When I try `wp --require=custom-cmd.php help`
    Then STDERR should contain:
      """
      Warning: The `testcmd with_debug` command is registering an argument '--debug' that conflicts with a global argument of the same name.
      """
    And STDERR should contain:
      """
      Warning: The `testcmd with_user` command is registering an argument '--user' that conflicts with a global argument of the same name.
      """

  Scenario: Skip global argument conflict warning with annotation
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      /**
       * Command with skip annotation
       *
       * ## OPTIONS
       *
       * [--debug]
       * : Debug flag that conflicts with global
       *
       * @skipglobalargcheck
       * @when before_wp_load
       */
      $foo = function ( $args, $assoc_args ) {
          WP_CLI::success( 'Command executed' );
      };
      WP_CLI::add_command( 'skipwarning', $foo );

      /**
       * Command without skip annotation
       *
       * ## OPTIONS
       *
       * [--quiet]
       * : Quiet flag that conflicts with global
       *
       * @when before_wp_load
       */
      $bar = function ( $args, $assoc_args ) {
          WP_CLI::success( 'Command executed' );
      };
      WP_CLI::add_command( 'showwarning', $bar );
      """

    When I try `wp --require=custom-cmd.php help`
    Then STDERR should not contain:
      """
      Warning: The `skipwarning` command is registering an argument '--debug' that conflicts with a global argument of the same name.
      """
    And STDERR should contain:
      """
      Warning: The `showwarning` command is registering an argument '--quiet' that conflicts with a global argument of the same name.
      """

  Scenario: Declarative deprecations for commands and arguments
    Given an empty directory
    And a custom-cmd.php file:
      """
      <?php
      /**
       * Deprecated command.
       *
       * ## OPTIONS
       *
       * [--old=<old>]
       * : Old parameter.
       * ---
       * deprecated: Use `--new` instead.
       * ---
       *
       * [--old-with-default=<old-with-default>]
       * : Old parameter with default.
       * ---
       * default: fallback
       * deprecated: Use `--new-with-default` instead.
       * ---
       *
       * [--no-desc=<no-desc>]
       * ---
       * deprecated: Use `--other` instead.
       * ---
       *
       * @synopsis [--old=<old>] [--old-with-default=<old-with-default>] [--no-desc=<no-desc>]
       * @deprecated Use `wp replacement` instead.
       * @when before_wp_load
       */
      $deprecated = function ( $args, $assoc_args ) {
          WP_CLI::success( 'Deprecated command executed' );
      };
      WP_CLI::add_command( 'deprecated-cmd', $deprecated );

      /**
       * Bare deprecated command.
       *
       * @deprecated
       * @when before_wp_load
       */
      $bare_deprecated = function ( $args, $assoc_args ) {
          WP_CLI::success( 'Bare deprecated command executed' );
      };
      WP_CLI::add_command( 'bare-deprecated-cmd', $bare_deprecated );
      """

    When I run `wp --require=custom-cmd.php help deprecated-cmd`
    Then STDOUT should contain:
      """
      Deprecated: Use `wp replacement` instead.
      """
    And STDOUT should contain:
      """
      Old parameter. Deprecated: Use `--new` instead.
      """
    And STDOUT should contain:
      """
      Old parameter with default. Deprecated: Use `--new-with-default` instead.
      """
    And STDOUT should contain:
      """
        [--no-desc=<no-desc>]
          Deprecated: Use `--other` instead.
      """

    When I run `wp --require=custom-cmd.php help bare-deprecated-cmd`
    Then STDOUT should contain:
      """
      Deprecated.
      """

    When I try `wp --require=custom-cmd.php bare-deprecated-cmd`
    Then STDERR should contain:
      """
      Warning: The `bare-deprecated-cmd` command is deprecated.
      """
    And STDERR should not contain:
      """
      @when
      """
    And STDOUT should contain:
      """
      Success: Bare deprecated command executed
      """

    When I try `wp --require=custom-cmd.php deprecated-cmd --old=value`
    Then STDERR should contain:
      """
      Warning: The `deprecated-cmd` command is deprecated. Use `wp replacement` instead.
      """
    And STDERR should contain:
      """
      Warning: The `--old` argument for `deprecated-cmd` is deprecated. Use `--new` instead.
      """
    And STDERR should not contain:
      """
      Warning: The `--old-with-default` argument for `deprecated-cmd` is deprecated.
      """
    And STDOUT should contain:
      """
      Success: Deprecated command executed
      """

    When I try `wp --require=custom-cmd.php deprecated-cmd --old-with-default=custom`
    Then STDERR should contain:
      """
      Warning: The `deprecated-cmd` command is deprecated. Use `wp replacement` instead.
      """
    And STDERR should contain:
      """
      Warning: The `--old-with-default` argument for `deprecated-cmd` is deprecated. Use `--new-with-default` instead.
      """
    And STDERR should not contain:
      """
      Warning: The `--old` argument for `deprecated-cmd` is deprecated.
      """
    And STDOUT should contain:
      """
      Success: Deprecated command executed
      """

    When I try `wp --require=custom-cmd.php deprecated-cmd --no-desc=custom`
    Then STDERR should contain:
      """
      Warning: The `--no-desc` argument for `deprecated-cmd` is deprecated. Use `--other` instead.
      """

    Given a prompt-val file:
      """
      val
      """

    When I try `wp --prompt=old --require=custom-cmd.php deprecated-cmd < prompt-val`
    Then STDERR should contain:
      """
      Warning: The `--old` argument for `deprecated-cmd` is deprecated. Use `--new` instead.
      """

  Scenario: Commands registered by class name are only materialized when needed
    Given an empty directory
    And a lazy-cmd.php file:
      """
      <?php
      /**
       * My lazy command.
       */
      class My_Lazy_Command extends WP_CLI_Command {
          /**
           * Says hello.
           *
           * @when before_wp_load
           */
          public function hello() {
              WP_CLI::success( 'Hello from lazy command.' );
          }
      }

      WP_CLI::add_command( 'my-lazy', 'My_Lazy_Command' );
      """

    When I run `wp --require=lazy-cmd.php --debug=commands cli version 2>&1`
    Then STDOUT should contain:
      """
      Registering lazy command: my-lazy
      """
    And STDOUT should not contain:
      """
      Adding command: my-lazy
      """

    When I run `wp --require=lazy-cmd.php my-lazy hello`
    Then STDOUT should be:
      """
      Success: Hello from lazy command.
      """

    When I run `wp --require=lazy-cmd.php help my-lazy`
    Then STDOUT should contain:
      """
      My lazy command.
      """
    And STDOUT should match /hello\s+Says hello\./

  Scenario: A lazily registered command keeps the class definition that was available when it was first registered
    Given an empty directory
    And a project/Shadowed_Command.php file:
      """
      <?php
      class Shadowed_Command extends WP_CLI_Command {
          /**
           * Says hello.
           *
           * @when before_wp_load
           */
          public function hello() {
              WP_CLI::success( 'Hello from the project.' );
          }
      }
      """
    And a bundled/Shadowed_Command.php file:
      """
      <?php
      class Shadowed_Command extends WP_CLI_Command {
          /**
           * Says hello.
           *
           * @when before_wp_load
           */
          public function hello() {
              WP_CLI::success( 'Hello from the bundle.' );
          }
      }
      """
    And a shadowed-cmd.php file:
      """
      <?php
      if ( ! class_exists( 'Composer\Autoload\ClassLoader', false ) ) {
          require WP_CLI_VENDOR_DIR . '/composer/ClassLoader.php';
      }

      $project_loader = new Composer\Autoload\ClassLoader();
      $project_loader->addClassMap( [ 'Shadowed_Command' => __DIR__ . '/project/Shadowed_Command.php' ] );
      $project_loader->register( true );

      WP_CLI::add_command( 'shadowed', 'Shadowed_Command' );

      // A loader registered later, like the one of a Phar that bundles an
      // older copy of the same command, is consulted first.
      $bundled_loader = new Composer\Autoload\ClassLoader();
      $bundled_loader->addClassMap( [ 'Shadowed_Command' => __DIR__ . '/bundled/Shadowed_Command.php' ] );
      $bundled_loader->register( true );

      WP_CLI::add_command( 'shadowed', 'Shadowed_Command' );
      """

    When I run `wp --require=shadowed-cmd.php shadowed hello`
    Then STDOUT should be:
      """
      Success: Hello from the project.
      """

  Scenario: A deferred lazily registered command keeps the class definition that was available when it was first registered
    Given an empty directory
    And a project/Shadowed_Child_Command.php file:
      """
      <?php
      class Shadowed_Child_Command extends WP_CLI_Command {
          /**
           * Says hello.
           *
           * @when before_wp_load
           */
          public function hello() {
              WP_CLI::success( 'Hello from the project.' );
          }
      }
      """
    And a bundled/Shadowed_Child_Command.php file:
      """
      <?php
      class Shadowed_Child_Command extends WP_CLI_Command {
          /**
           * Says hello.
           *
           * @when before_wp_load
           */
          public function hello() {
              WP_CLI::success( 'Hello from the bundle.' );
          }
      }
      """
    And a shadowed-cmd.php file:
      """
      <?php
      if ( ! class_exists( 'Composer\Autoload\ClassLoader', false ) ) {
          require WP_CLI_VENDOR_DIR . '/composer/ClassLoader.php';
      }

      $project_loader = new Composer\Autoload\ClassLoader();
      $project_loader->addClassMap( [ 'Shadowed_Child_Command' => __DIR__ . '/project/Shadowed_Child_Command.php' ] );
      $project_loader->register( true );

      // Deferred until its parent command exists, and given with a leading backslash.
      WP_CLI::add_command( 'shadowed-parent child', '\Shadowed_Child_Command' );

      $bundled_loader = new Composer\Autoload\ClassLoader();
      $bundled_loader->addClassMap( [ 'Shadowed_Child_Command' => __DIR__ . '/bundled/Shadowed_Child_Command.php' ] );
      $bundled_loader->register( true );

      /**
       * Parent command.
       */
      class Shadowed_Parent_Command extends WP_CLI\Dispatcher\CommandNamespace {}

      WP_CLI::add_command( 'shadowed-parent', 'Shadowed_Parent_Command' );
      """

    When I run `wp --require=shadowed-cmd.php shadowed-parent child hello`
    Then STDOUT should be:
      """
      Success: Hello from the project.
      """

  Scenario: A lazily registered command respects an autoloader that comes before the Composer one
    Given an empty directory
    And a project/Preceded_Command.php file:
      """
      <?php
      class Preceded_Command extends WP_CLI_Command {
          /**
           * Says hello.
           *
           * @when before_wp_load
           */
          public function hello() {
              WP_CLI::success( 'Hello from the project.' );
          }
      }
      """
    And a bundled/Preceded_Command.php file:
      """
      <?php
      class Preceded_Command extends WP_CLI_Command {
          /**
           * Says hello.
           *
           * @when before_wp_load
           */
          public function hello() {
              WP_CLI::success( 'Hello from the bundle.' );
          }
      }
      """
    And a preceded-cmd.php file:
      """
      <?php
      if ( ! class_exists( 'Composer\Autoload\ClassLoader', false ) ) {
          require WP_CLI_VENDOR_DIR . '/composer/ClassLoader.php';
      }

      spl_autoload_register(
          static function ( $class_name ) {
              if ( 'Preceded_Command' === $class_name ) {
                  require __DIR__ . '/project/Preceded_Command.php';
              }
          },
          true,
          true
      );

      $bundled_loader = new Composer\Autoload\ClassLoader();
      $bundled_loader->addClassMap( [ 'Preceded_Command' => __DIR__ . '/bundled/Preceded_Command.php' ] );
      $bundled_loader->register();

      WP_CLI::add_command( 'preceded', 'Preceded_Command' );
      """

    When I run `wp --require=preceded-cmd.php preceded hello`
    Then STDOUT should be:
      """
      Success: Hello from the project.
      """

  Scenario: A lazily registered command loads its parent class from the same autoloader that found it
    Given an empty directory
    And a project/Shadowed_Base_Command.php file:
      """
      <?php
      abstract class Shadowed_Base_Command extends WP_CLI_Command {
          const SOURCE = 'project';
      }
      """
    And a project/Shadowed_Derived_Command.php file:
      """
      <?php
      class Shadowed_Derived_Command extends Shadowed_Base_Command {
          /**
           * Reports where the base class was loaded from.
           *
           * @when before_wp_load
           */
          public function hello() {
              WP_CLI::success( 'Hello from ' . self::SOURCE . '.' );
          }
      }
      """
    And a bundled/Shadowed_Base_Command.php file:
      """
      <?php
      abstract class Shadowed_Base_Command extends WP_CLI_Command {}
      """
    And a bundled/Shadowed_Derived_Command.php file:
      """
      <?php
      class Shadowed_Derived_Command extends Shadowed_Base_Command {
          /**
           * Reports where the base class was loaded from.
           *
           * @when before_wp_load
           */
          public function hello() {
              WP_CLI::success( 'Hello from bundle.' );
          }
      }
      """
    And a shadowed-parent-cmd.php file:
      """
      <?php
      if ( ! class_exists( 'Composer\Autoload\ClassLoader', false ) ) {
          require WP_CLI_VENDOR_DIR . '/composer/ClassLoader.php';
      }

      $project_loader = new Composer\Autoload\ClassLoader();
      $project_loader->addClassMap(
          [
              'Shadowed_Base_Command'    => __DIR__ . '/project/Shadowed_Base_Command.php',
              'Shadowed_Derived_Command' => __DIR__ . '/project/Shadowed_Derived_Command.php',
          ]
      );
      $project_loader->register( true );

      WP_CLI::add_command( 'shadowed-derived', 'Shadowed_Derived_Command' );

      // A loader registered later is prepended ahead of the first one.
      // Materializing the command must not split the subclass and its parent across loaders.
      $bundled_loader = new Composer\Autoload\ClassLoader();
      $bundled_loader->addClassMap(
          [
              'Shadowed_Base_Command'    => __DIR__ . '/bundled/Shadowed_Base_Command.php',
              'Shadowed_Derived_Command' => __DIR__ . '/bundled/Shadowed_Derived_Command.php',
          ]
      );
      $bundled_loader->register( true );

      WP_CLI::add_command( 'shadowed-derived', 'Shadowed_Derived_Command' );
      """

    When I run `wp --require=shadowed-parent-cmd.php shadowed-derived hello`
    Then STDOUT should be:
      """
      Success: Hello from project.
      """

  Scenario: Command options with pipe-separated positionals and text after YAML block parse cleanly
    Given an empty directory
    And a docparser-cmd.php file:
      """
      <?php
      /**
       * Test command with pipe-separated positional and note after YAML block.
       *
       * ## OPTIONS
       *
       * <plugin|zip>
       * : Plugin slug or zip path.
       *
       * [--format=<format>]
       * : Output format.
       * ---
       * default: table
       * options:
       *   - table
       *   - json
       * ---
       * Note: Applies to standard output.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'docparser-test',
          function ( $args, $assoc_args ) {
              $path = array( 'docparser-test' );
              $cmd  = WP_CLI::get_root_command()->find_subcommand( $path );
              $doc  = $cmd->get_docparser();
              WP_CLI::line( 'desc=' . $doc->get_arg_desc( 'plugin|zip' ) );
              WP_CLI::line( 'yaml=' . json_encode( $doc->get_param_args( 'format' ) ) );
              WP_CLI::line( $args[0] . ':' . $assoc_args['format'] );
          }
      );
      """
    And a prompt-input file:
      """
      my-plugin
      json
      """

    When I run `wp --require=docparser-cmd.php docparser-test --prompt < prompt-input`
    Then STDERR should be empty
    And STDOUT should contain:
      """
      desc=Plugin slug or zip path.
      yaml={"default":"table","options":["table","json"]}
      my-plugin:json
      """

  Scenario: Bundled framework commands and third-party commands report accurate is_bundled() provenance
    Given an empty directory
    And a check-bundled.php file:
      """
      <?php
      // Register a third-party subcommand on `cli` during --require, which loads
      // framework `cli` commands on demand before RegisterFrameworkCommands runs.
      WP_CLI::add_command(
          'cli custom-sub',
          function () {
              WP_CLI::line( 'custom-sub' );
          },
          [ 'when' => 'before_wp_load' ]
      );

      // Register a third-party subcommand on a bundled Composer command package.
      WP_CLI::add_command(
          'core custom-sub',
          function () {
              WP_CLI::line( 'core-custom-sub' );
          },
          [ 'when' => 'before_wp_load' ]
      );

      WP_CLI::add_command(
          'inspect-bundled',
          function () {
              $root  = WP_CLI::get_root_command();
              $paths = [
                  [ 'cli' ],
                  [ 'cli', 'info' ],
                  [ 'cli', 'cache' ],
                  [ 'cli', 'alias' ],
                  [ 'cli', 'custom-sub' ],
                  [ 'help' ],
                  [ 'core' ],
                  [ 'core', 'custom-sub' ],
                  [ 'inspect-bundled' ],
              ];
              foreach ( $paths as $path ) {
                  $args = $path;
                  $cmd  = $root;
                  while ( ! empty( $args ) && $cmd ) {
                      $cmd = $cmd->find_subcommand( $args );
                  }
                  $label = implode( ' ', $path );
                  $flag  = ( $cmd && $cmd->is_bundled() ) ? 'true' : 'false';
                  WP_CLI::line( "{$label}: {$flag}" );
              }
          },
          [ 'when' => 'before_wp_load' ]
      );
      """

    When I run `wp --require=check-bundled.php inspect-bundled`
    Then STDOUT should be:
      """
      cli: true
      cli info: true
      cli cache: true
      cli alias: true
      cli custom-sub: false
      help: true
      core: true
      core custom-sub: false
      inspect-bundled: false
      """
    And STDERR should be empty

    Given a preload-autoloader.php file:
      """
      <?php
      require WP_CLI_VENDOR_DIR . '/autoload.php';
      """

    When I run `wp --require=preload-autoloader.php --require=check-bundled.php inspect-bundled`
    Then STDOUT should be:
      """
      cli: true
      cli info: true
      cli cache: true
      cli alias: true
      cli custom-sub: false
      help: true
      core: true
      core custom-sub: false
      inspect-bundled: false
      """
    And STDERR should be empty

