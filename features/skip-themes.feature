Feature: Skipping themes

  Scenario: Skipping themes via global flag
    Given a WP installation
    # Themes will already be installed on WP core trunk.
    And these installed themes:
      """
      twentysixteen
      """
    And these installed and active themes:
      """
      twentyseventeen
      """

    When I run `wp eval "var_export( function_exists( 'twentyseventeen_body_classes' ) );"`
    Then STDOUT should be:
      """
      true
      """
    And STDERR should be empty

    # The specified theme should be skipped
    When I run `wp --skip-themes=twentyseventeen eval "var_export( function_exists( 'twentyseventeen_body_classes' ) );"`
    Then STDOUT should be:
      """
      false
      """
    And STDERR should be empty

    # All themes should be skipped
    When I run `wp --skip-themes eval "var_export( function_exists( 'twentyseventeen_body_classes' ) );"`
    Then STDOUT should be:
      """
      false
      """
    And STDERR should be empty

    # Skip another theme
    When I run `wp --skip-themes=twentysixteen eval "var_export( function_exists( 'twentyseventeen_body_classes' ) );"`
    Then STDOUT should be:
      """
      true
      """
    And STDERR should be empty

    # The specified theme should still show up as an active theme
    When I run `wp --skip-themes theme get twentyseventeen --field=status`
    Then STDOUT should be:
      """
      active
      """
    And STDERR should be empty

    # Skip several themes
    When I run `wp --skip-themes=twentysixteen,twentyseventeen eval "var_export( function_exists( 'twentyseventeen_body_classes' ) );"`
    Then STDOUT should be:
      """
      false
      """
    And STDERR should be empty

  Scenario: Skipping themes with a space after the comma in the list
    Given a WP installation
    And these installed themes:
      """
      twentysixteen
      """
    And these installed and active themes:
      """
      twentyseventeen
      """

    When I run `wp --skip-themes="twentysixteen, twentyseventeen" eval "var_export( function_exists( 'twentyseventeen_body_classes' ) );"`
    Then STDOUT should be:
      """
      false
      """
    And STDERR should be empty

  # The Moina theme requires PHP 7.4+.
  @require-php-7.4
  Scenario: Skip parent and child themes
    Given a WP installation
    And these installed themes:
      """
      moina
      moina-blog
      """

    When I run `wp theme activate moina`
    And I run `wp eval "var_export( function_exists( 'moina_setup' ) );"`
    Then STDOUT should be:
      """
      true
      """

    When I run `wp --skip-themes=moina eval "var_export( function_exists( 'moina_setup' ) );"`
    Then STDOUT should be:
      """
      false
      """
    And STDERR should be empty

    When I run `wp theme activate moina-blog`
    And I run `wp eval "var_export( function_exists( 'moina_setup' ) );"`
    Then STDOUT should be:
      """
      true
      """

    When I run `wp eval "var_export( function_exists( 'moina_blog_scripts' ) );"`
    Then STDOUT should be:
      """
      true
      """

    When I run `wp --skip-themes=moina-blog eval "var_export( function_exists( 'moina_setup' ) );"`
    Then STDOUT should be:
      """
      false
      """
    And STDERR should be empty

    When I run `wp --skip-themes=moina-blog eval "var_export( function_exists( 'moina_blog_scripts' ) );"`
    Then STDOUT should be:
      """
      false
      """
    And STDERR should be empty

    When I run `wp --skip-themes=moina-blog eval "echo get_template_directory();"`
    Then STDOUT should contain:
      """
      wp-content/themes/moina
      """
    And STDERR should be empty

    When I run `wp --skip-themes=moina-blog eval "echo get_stylesheet_directory();"`
    Then STDOUT should contain:
      """
      wp-content/themes/moina-blog
      """
    And STDERR should be empty

  Scenario: Skipping multiple themes via config file
    Given a WP installation
    And a wp-cli.yml file:
      """
      skip-themes:
        - classic
        - default
      """
    And these installed and active themes:
      """
      classic
      """
    And these installed themes:
      """
      default
      """

    # The classic theme should show up as an active theme
    # The default theme should show up as an installed theme
    When I run `wp theme list --fields=name,status --format=csv`
    Then STDOUT should contain:
      """
      classic,active
      default,inactive
      """
    And STDERR should be empty

    And I run `wp theme activate default`

    # The default theme should be skipped
    When I run `wp eval "var_export( function_exists( 'kubrick_head' ) );"`
    Then STDOUT should be:
      """
      false
      """
    And STDERR should be empty

  @require-wp-6.1 @require-php-7.4
  Scenario: Skip a theme using block patterns
    Given a WP installation
    And these installed and active themes:
      """
      blockline
      """

    When I run `wp eval "var_dump( function_exists( 'blockline_support' ) );"`
    Then STDOUT should be:
      """
      bool(true)
      """

    When I run `wp --skip-themes=blockline eval "var_dump( function_exists( 'blockline_support' ) );"`
    Then STDOUT should be:
      """
      bool(false)
      """

  @require-wp-6.1 @require-php-7.4
  Scenario: Skip a theme using block patterns with Gutenberg active
    Given a WP installation
    And these installed and active plugins:
      """
      gutenberg
      """
    And these installed and active themes:
      """
      blockline
      """

    When I run `wp eval "var_dump( function_exists( 'blockline_support' ) );"`
    Then STDOUT should be:
      """
      bool(true)
      """

    When I run `wp --skip-themes=blockline eval "var_dump( function_exists( 'blockline_support' ) );"`
    Then STDOUT should be:
      """
      bool(false)
      """

  @require-wp-5.2
  Scenario: Display a custom error message when themes/functions.php causes the fatal
    Given a WP installation
    And a wp-content/themes/functions.php file:
      """
      <?php
      wp_cli_function_doesnt_exist_5240();
      """

    When I try `wp --skip-themes plugin list`
    Then STDERR should contain:
      """
      Error: There has been a critical error on this website.
      """
    And STDERR should contain:
      """
      An unexpected functions.php file in the themes directory may have caused this internal server error.
      """
