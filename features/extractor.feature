Feature: Extractor

  Scenario: Extracts tar.gz files with long path names
    Given an empty directory

    When I run `wp core download https://downloads.wordpress.org/release/wordpress-7.0.tar.gz --force`
    Then the {RUN_DIR} directory should contain:
    """
    index.php
    license.txt
    """
    And the wp-includes/php-ai-client/src/Providers/Models/TextToSpeechConversion/Contracts/TextToSpee file should not exist
    And the wp-includes/php-ai-client/src/Providers/Models/TextToSpeechConversion/Contracts/TextToSpeechConversionOperationModelInterface.php file should exist

  Scenario: Fails when ZipArchive cannot extract archive contents
    Given an empty directory
    And a test-zip.php file:
      """
      <?php
      $zip_file = getcwd() . '/collision.zip';
      $dest_dir = getcwd() . '/dest';
      $zip = new ZipArchive();
      if ( true !== $zip->open( $zip_file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
          WP_CLI::error( 'Could not create test archive.' );
      }
      $zip->addFromString( 'pkg/a', 'file content' );
      $zip->addFromString( 'pkg/a/b.txt', 'nested content' );
      $zip->close();
      try {
          WP_CLI\Extractor::extract( $zip_file, $dest_dir );
          WP_CLI::line( 'UNEXPECTED_SUCCESS' );
      } catch ( Exception $e ) {
          WP_CLI::error( $e->getMessage() );
      }
      """

    When I try `wp eval-file test-zip.php --skip-wordpress`
    Then the return code should be 1
    And STDOUT should be empty
    And STDERR should contain:
      """
      ZipArchive failed to unzip
      """

