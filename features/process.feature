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
