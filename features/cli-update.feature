Feature: Update WP-CLI Phar download error handling

  Scenario: Fails with clear error when Phar download returns non-200 HTTP status
    Given an empty directory
    And a test-download-http-error.php file:
      """
      <?php
      require_once WP_CLI_ROOT . '/php/commands/src/CLI_Command.php';
      WP_CLI\RequestsLibrary::register_autoloader();

      $transport = new class() implements \WpOrg\Requests\Transport {
          public function request( $url, $headers = array(), $data = array(), $options = array() ) {
              if ( ! empty( $options['filename'] ) ) {
                  file_put_contents( $options['filename'], '<html>503 Service Unavailable</html>' );
              }
              return "HTTP/1.1 503 Service Unavailable\r\nContent-Type: text/html\r\nContent-Length: 34";
          }

          public function request_multiple( $requests, $options ) {
              throw new Exception( 'Not implemented' );
          }

          public static function test( $capabilities = array() ) {
              return true;
          }
      };

      WP_CLI::add_hook(
          'http_request_options',
          static function ( $options ) use ( $transport ) {
              $options['transport'] = $transport;
              return $options;
          }
      );

      $temp        = WP_CLI\Utils\make_temp_file( 'wp_', '.phar' );
      $cli_command = new CLI_Command();
      $method      = new ReflectionMethod( $cli_command, 'download_phar' );
      if ( PHP_VERSION_ID < 80100 ) {
          $method->setAccessible( true );
      }
      $method->invoke( $cli_command, 'https://example.com/wp-cli.phar', $temp, array() );
      """

    When I try `wp eval-file test-download-http-error.php --skip-wordpress`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Failed to download release (HTTP code 503).
      """
    And STDERR should not contain:
      """
      sha512 hash
      """

  Scenario: Fails with clear error when downloaded Phar size does not match Content-Length
    Given an empty directory
    And a test-download-truncated.php file:
      """
      <?php
      require_once WP_CLI_ROOT . '/php/commands/src/CLI_Command.php';
      WP_CLI\RequestsLibrary::register_autoloader();

      $transport = new class() implements \WpOrg\Requests\Transport {
          public function request( $url, $headers = array(), $data = array(), $options = array() ) {
              if ( ! empty( $options['filename'] ) ) {
                  file_put_contents( $options['filename'], 'partial-phar-bytes' );
              }
              return "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\nContent-Length: 5828830";
          }

          public function request_multiple( $requests, $options ) {
              throw new Exception( 'Not implemented' );
          }

          public static function test( $capabilities = array() ) {
              return true;
          }
      };

      WP_CLI::add_hook(
          'http_request_options',
          static function ( $options ) use ( $transport ) {
              $options['transport'] = $transport;
              return $options;
          }
      );

      $temp        = WP_CLI\Utils\make_temp_file( 'wp_', '.phar' );
      $cli_command = new CLI_Command();
      $method      = new ReflectionMethod( $cli_command, 'download_phar' );
      if ( PHP_VERSION_ID < 80100 ) {
          $method->setAccessible( true );
      }
      $method->invoke( $cli_command, 'https://example.com/wp-cli.phar', $temp, array() );
      """

    When I try `wp eval-file test-download-truncated.php --skip-wordpress`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Failed to download release: downloaded file size (18 bytes) does not match expected Content-Length (5828830 bytes).
      """

  Scenario: Fails with clear error when release sha512 response is invalid
    Given an empty directory
    And a test-invalid-sha512.php file:
      """
      <?php
      require_once WP_CLI_ROOT . '/php/commands/src/CLI_Command.php';
      WP_CLI\RequestsLibrary::register_autoloader();

      $transport = new class() implements \WpOrg\Requests\Transport {
          public function request( $url, $headers = array(), $data = array(), $options = array() ) {
              return "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\n\r\n<html>Blocked</html>";
          }

          public function request_multiple( $requests, $options ) {
              throw new Exception( 'Not implemented' );
          }

          public static function test( $capabilities = array() ) {
              return true;
          }
      };

      WP_CLI::add_hook(
          'http_request_options',
          static function ( $options ) use ( $transport ) {
              $options['transport'] = $transport;
              return $options;
          }
      );

      $temp = WP_CLI\Utils\make_temp_file( 'wp_', '.phar' );
      file_put_contents( $temp, 'fake-phar-content' );
      $cli_command = new CLI_Command();
      $method      = new ReflectionMethod( $cli_command, 'validate_hash' );
      if ( PHP_VERSION_ID < 80100 ) {
          $method->setAccessible( true );
      }
      $method->invoke( $cli_command, $temp, 'https://example.com/wp-cli.phar.sha512' );
      """

    When I try `wp eval-file test-invalid-sha512.php --skip-wordpress`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid sha512 hash received for release.
      """
