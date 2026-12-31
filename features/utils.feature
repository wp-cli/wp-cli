Feature: Utilities that do NOT depend on WordPress code

  @require-mysql @skip-windows
  Scenario Outline: Check that `proc_open()` and `proc_close()` aren't disabled for `Utils\run_mysql_command()`
    When I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--ddisable_functions=<func>} --skip-wordpress eval "WP_CLI\Utils\run_mysql_command( null, array() );"`
    Then STDERR should contain:
      """
      Error: Cannot do 'run_mysql_command': The PHP functions `proc_open()` and/or `proc_close()` are disabled
      """
    And STDOUT should be empty
    And the return code should be 1

    Examples:
      | func       |
      | proc_open  |
      | proc_close |

  @require-mysql-or-mariadb
  Scenario Outline: Database type defaults to MySQL when `proc_open()` or `proc_close()` is disabled
    # Without a client there is nothing to probe, so the scenario would pass with or without the guard.
    When I run `wp --skip-wordpress eval "echo WP_CLI\Utils\get_mysql_binary_path();"`
    Then STDOUT should not be empty

    When I run `{INVOKE_WP_CLI_WITH_PHP_ARGS--ddisable_functions=<func>} --skip-wordpress eval "echo WP_CLI\Utils\get_db_type();"`
    Then STDOUT should be:
      """
      mysql
      """

    Examples:
      | func       |
      | proc_open  |
      | proc_close |

  @skip-windows
  Scenario Outline: Check that `proc_open()` and `proc_close()` aren't disabled for `Utils\launch_editor_for_input()`
    When I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--ddisable_functions=<func>} --skip-wordpress eval "WP_CLI\Utils\launch_editor_for_input( null, null );"`
    Then STDERR should contain:
      """
      Error: Cannot do 'launch_editor_for_input': The PHP functions `proc_open()` and/or `proc_close()` are disabled
      """
    And STDOUT should be empty
    And the return code should be 1

    Examples:
      | func       |
      | proc_open  |
      | proc_close |

  @require-mysql
  Scenario: Check that `Utils\run_mysql_command()` uses STDOUT and STDERR by default
    When I run `wp --skip-wordpress eval "WP_CLI\Utils\run_mysql_command( '{MYSQL_BINARY} --no-defaults', [ 'user' => '{DB_USER}', 'pass' => '{DB_PASSWORD}', 'host' => '{DB_HOST}', 'execute' => 'SHOW DATABASES;' ] );"`
    Then STDOUT should contain:
      """
      Database
      """
    And STDOUT should contain:
      """
      information_schema
      """
    And STDERR should be empty

    When I try `wp --skip-wordpress eval "WP_CLI\Utils\run_mysql_command( '{MYSQL_BINARY} --no-defaults', [ 'user' => '{DB_USER}', 'pass' => '{DB_PASSWORD}', 'host' => '{DB_HOST}', 'execute' => 'broken query' ]);"`
    Then STDOUT should be empty
    And STDERR should contain:
      """
      You have an error in your SQL syntax
      """

  @require-mysql
  Scenario: Check that `Utils\run_mysql_command()` can return data and errors if requested
    Given an empty directory
    And a mysql-settings.txt file:
      """
      {MYSQL_BINARY}
      {DB_USER}
      {DB_PASSWORD}
      {DB_HOST}
      """
    And a run-mysql.php file:
      """
      <?php
      list( $binary, $user, $password, $host ) = file( 'mysql-settings.txt', FILE_IGNORE_NEW_LINES );
      list( $stdout, $stderr ) = WP_CLI\Utils\run_mysql_command(
          $binary . ' --no-defaults',
          [
              'user'    => $user,
              'pass'    => $password,
              'host'    => $host,
              'execute' => $args[0],
          ],
          null,
          false
      );
      fwrite( STDOUT, strtoupper( $stdout ) );
      fwrite( STDERR, strtoupper( $stderr ) );
      """
    When I run `wp eval-file run-mysql.php "SHOW DATABASES;" --skip-wordpress`
    Then STDOUT should not contain:
      """
      Database
      """
    And STDOUT should contain:
      """
      DATABASE
      """
    And STDOUT should not contain:
      """
      information_schema
      """
    And STDOUT should contain:
      """
      INFORMATION_SCHEMA
      """
    And STDERR should be empty

    When I try `wp eval-file run-mysql.php "broken query" --skip-wordpress`
    Then STDOUT should be empty
    And STDERR should not contain:
      """
      You have an error in your SQL syntax
      """
    And STDERR should contain:
      """
      YOU HAVE AN ERROR IN YOUR SQL SYNTAX
      """

  Scenario: Check `Utils\get_temp_dir()` when `sys_temp_dir` directive set
    # `sys_temp_dir` set to unwritable.
    When I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--dsys_temp_dir=\\tmp\\} --skip-wordpress eval "echo WP_CLI\Utils\get_temp_dir();"`
    Then STDERR should contain:
      """
      Warning: Temp directory isn't writable
      """
    And STDERR should contain:
      """
      \tmp/
      """
    And STDOUT should be:
      """
      \tmp/
      """
    And the return code should be 0

    # `sys_temp_dir` unset.
    When I run `{INVOKE_WP_CLI_WITH_PHP_ARGS--dsys_temp_dir=} --skip-wordpress eval "echo WP_CLI\Utils\get_temp_dir();"`
    Then STDOUT should match /\/$/

  @require-mysql
  Scenario: Ensure that Utils\run_mysql_command() passes through without reading full DB into memory
    Given a WP install

    And I run `php -r "echo str_repeat( '.', 1048576 );"`
    And STDOUT should not be empty
    And save STDOUT as {ONE_MB_OF_DATA}
    And a create-sql-file.php file:
      """
      <?php
      $row = "('" . str_repeat( '.', 1048576 ) . "')";
      $fp  = fopen( 'test_db.sql', 'wb' );
      fwrite( $fp, "CREATE TABLE `custom_table` (`key` INT(5) UNSIGNED NOT NULL AUTO_INCREMENT, `text` LONGTEXT, PRIMARY KEY (`key`) );\n" );
      fwrite( $fp, "INSERT INTO `custom_table` (`text`) VALUES\n" );
      for ( $i = 1; $i <= 60; $i++ ) {
          fwrite( $fp, $row . ",\n" );
      }
      fwrite( $fp, $row . ";\n" );
      fclose( $fp );
      """
    And I run `php create-sql-file.php`
    And I run `php -r "exit( filesize( 'test_db.sql' ) > 52428800 ? 0 : 1 );"`
    And a calculate_host_string.sh file:
      """
      #!/bin/bash
      FULL_HOST="{DB_HOST}"
      PORT=""
      HOST_STRING=""
      case ${FULL_HOST##*[]]} in
        (*:*) HOST=${FULL_HOST%:*} PORT=${FULL_HOST##*:};;
        (*)   HOST=$FULL_HOST;;
      esac
      HOST_STRING="--host=$HOST"
      if [ -n "$PORT" ]; then
        HOST_STRING="$HOST_STRING --port=$PORT --protocol=tcp"
      fi
      echo "$HOST_STRING"
      """
    And I run `bash calculate_host_string.sh`
    And STDOUT should contain:
      """
      --host
      """
    And save STDOUT as {DB_HOST_STRING}

    When I try `{MYSQL_BINARY} --database={DB_NAME} --user={DB_ROOT_USER} --password={DB_ROOT_PASSWORD} {DB_HOST_STRING} -e "SET GLOBAL max_allowed_packet=64*1024*1024;"`
    Then the return code should be 0

    # This throws a warning because of the password.
    When I try `{MYSQL_BINARY} --database={DB_NAME} --user={DB_USER} --password={DB_PASSWORD} {DB_HOST_STRING} < test_db.sql`
    Then the return code should be 0

    # The --skip-column-statistics flag is not always present.
    Given a dump-settings.txt file:
      """
      {SQL_DUMP_COMMAND}
      {DB_NAME}
      {DB_USER}
      {DB_PASSWORD}
      {DB_HOST}
      """
    And a dump-db.php file:
      """
      <?php
      list( $dump_command, $db_name, $user, $password, $host ) = file( 'dump-settings.txt', FILE_IGNORE_NEW_LINES );
      $escaped_dump = escapeshellarg( $dump_command );
      $help         = WP_CLI\Process::create( $escaped_dump . ' --help', null, null )->run();
      $extra_flag   = false !== strpos( $help->stdout, 'column-statistics' ) ? ' --skip-column-statistics' : '';
      WP_CLI\Utils\run_mysql_command(
          '/usr/bin/env ' . $escaped_dump . $extra_flag . ' --no-tablespaces ' . escapeshellarg( $db_name ),
          [
              'user' => $user,
              'pass' => $password,
              'host' => $host,
          ],
          null,
          true
      );
      """

    # This throws a warning because of the password.
    When I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--dmemory_limit=256M -ddisable_functions=ini_set} eval-file dump-db.php`
    Then the return code should be 0
    And STDOUT should not be empty
    And STDOUT should contain:
      """
      CREATE TABLE
      """
    And STDOUT should contain:
      """
      {ONE_MB_OF_DATA}
      """

  @skip-windows
  Scenario: Pass an IPv6 host in square brackets to the MySQL client
    Given an empty directory
    And a fake-mysql file:
      """
      #!/bin/sh
      echo "$@"
      """

    When I run `chmod +x fake-mysql`
    And I run `wp --skip-wordpress eval "WP_CLI\Utils\run_mysql_command( './fake-mysql', [ 'host' => '[::1]:3307' ] );"`
    Then STDOUT should be:
      """
      --host=::1 --port=3307 --protocol=tcp
      """

    When I run `wp --skip-wordpress eval "WP_CLI\Utils\run_mysql_command( './fake-mysql', [ 'host' => '[2001:db8::1]' ] );"`
    Then STDOUT should be:
      """
      --host=2001:db8::1
      """

  @require-mysql @skip-windows
  Scenario: MySQL binary path is detected on Linux
    Given an empty directory
    When I run `wp --skip-wordpress eval "echo WP_CLI\Utils\get_mysql_binary_path();"`
    Then STDOUT should not be empty
    And STDERR should be empty
    And the return code should be 0

  @require-windows
  Scenario: MySQL binary path is detected on Windows
    Given an empty directory
    And a mysql.bat file:
      """
      @echo off
      echo mysql  Ver 8.4.0 for Win64
      """
    When I run `set "PATH=%CD%;%PATH%"&& wp --skip-wordpress eval "echo WP_CLI\Utils\get_mysql_binary_path();"`
    Then STDOUT should contain:
      """
      mysql.bat
      """
    And STDERR should be empty
    And the return code should be 0

  Scenario: RecursiveDataStructureTraverser handles numeric string keys
    Given an empty directory
    And a traverser.php file:
      """
      <?php
      $data      = array();
      $traverser = new WP_CLI\Traverser\RecursiveDataStructureTraverser( $data );
      $traverser->insert( array( '0' ), 'zero' );
      $traverser->insert( array( '1' ), 'one' );
      $traverser->update( array( '1' ), 'updated' );
      $got = $traverser->get( '0' );
      $traverser->delete( array( '0' ) );
      echo json_encode(
          array(
              'got'  => $got,
              'data' => $data,
          )
      ) . "\n";
      """

    When I run `wp eval-file traverser.php --skip-wordpress`
    Then STDERR should be empty
    And STDOUT should be:
      """
      {"got":"zero","data":{"1":"updated"}}
      """


  @skip-windows
  Scenario: SQL dump and check commands are found on PATH without which
    Given an empty directory
    And a fake-sql-tool file:
      """
      #!/bin/sh
      echo 'Ver 8.0'
      """
    When I run `chmod +x fake-sql-tool`
    And I run `for n in mysqldump mysqlcheck mariadb-dump mariadb-check; do cp fake-sql-tool $n; done`
    And I run `wp --skip-wordpress eval "putenv( 'PATH=' . getcwd() ); echo WP_CLI\Utils\get_sql_dump_command() . PHP_EOL . WP_CLI\Utils\get_sql_check_command();"`
    Then STDOUT should match /wp-cli-test-run.*dump\s+.*wp-cli-test-run.*check/s
    And STDERR should be empty
