Feature: Process

  Scenario: Process::run_check_stderr() ignores a Requests deprecation notice after a leading newline
    Given an empty directory
    And a check-process.php file:
      """
      <?php
      $messages = [
          'The PSR-0 `Requests_...` class names in the Requests library are deprecated.',
          'The PSR-0 `Requests_...` class names in the Request library are deprecated.',
      ];

      foreach ( $messages as $message ) {
          $code = "fwrite( STDERR, chr( 10 ) . '{$message}' . chr( 10 ) );";
          $cmd  = escapeshellarg( WP_CLI\Utils\get_php_binary() ) . ' -r ' . escapeshellarg( $code );
          $run  = WP_CLI\Process::create( $cmd, null, null )->run_check_stderr();
          WP_CLI::line( (string) $run->return_code );
      }

      $code = "fwrite( STDERR, chr( 10 ) . 'Unexpected error' . chr( 10 ) );";
      $cmd  = escapeshellarg( WP_CLI\Utils\get_php_binary() ) . ' -r ' . escapeshellarg( $code );
      try {
          WP_CLI\Process::create( $cmd, null, null )->run_check_stderr();
          WP_CLI::line( 'no-exception' );
      } catch ( RuntimeException $e ) {
          WP_CLI::line( 'threw' );
      }
      """

    When I run `wp eval-file check-process.php --skip-wordpress`
    Then STDOUT should be:
      """
      0
      0
      threw
      """
    And STDERR should be empty

  @skip-windows
  Scenario Outline: Process::run() captures large STDERR and STDOUT when stream functions are disabled
    Given an empty directory
    And a check-large-output.php file:
      """
      <?php
      foreach ( explode( ',', '<func>' ) as $function ) {
          if ( function_exists( $function ) ) {
              WP_CLI::error( $function . ' was not disabled.' );
          }
      }

      $code      = "fwrite( STDOUT, 'hi' ); fflush( STDOUT ); fwrite( STDERR, str_repeat( 'E', 199999 ) ); fwrite( STDOUT, str_repeat( 'O', 199998 ) ); fclose( STDOUT ); usleep( 200000 ); fwrite( STDERR, 'E' ); exit( 7 );";
      $cmd       = escapeshellarg( WP_CLI\Utils\get_php_binary() ) . ' -r ' . escapeshellarg( $code );
      $run       = WP_CLI\Process::create( $cmd, null, null )->run();
      $stdout_ok = ( 'hi' . str_repeat( 'O', 199998 ) ) === $run->stdout ? '200000' : 'mismatch:' . strlen( $run->stdout );
      $stderr_ok = str_repeat( 'E', 200000 ) === $run->stderr ? '200000' : 'mismatch:' . strlen( $run->stderr );
      WP_CLI::line( "code={$run->return_code} stdout={$stdout_ok} stderr={$stderr_ok}" );
      """

    When I run `{INVOKE_WP_CLI_WITH_PHP_ARGS--ddisable_functions=<func>} eval-file check-large-output.php --skip-wordpress`
    Then STDOUT should be:
      """
      code=7 stdout=200000 stderr=200000
      """
    And STDERR should be empty

    Examples:
      | func                              |
      | stream_select                     |
      | stream_set_blocking               |
      | stream_select,stream_set_blocking |
