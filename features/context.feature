Feature: Context handling via --context global flag

  Scenario: Auto context is the default
    Given a WP install
    And a context-logger.php file:
      """
      <?php
      WP_CLI::add_hook(
          'before_run_command',
          static function () {
              $context = WP_CLI::get_runner()->context_manager->get_context();
              WP_CLI::log( "Current context: {$context}" );
          }
      );
      """

    When I run `wp --require=context-logger.php eval ""`
    Then the return code should be 0
    And STDOUT should contain:
      """
      Current context: cli
      """

    When I run `wp --require=context-logger.php plugin list`
    Then the return code should be 0
    And STDOUT should contain:
      """
      Current context: admin
      """

  Scenario: CLI context can be selected
    Given a WP install

    When I run `wp --context=cli eval "var_export( is_admin() );"`
    Then the return code should be 0
    And STDOUT should be:
      """
      false
      """

    When I run `wp --context=cli eval "var_export( function_exists( \"media_handle_upload\" ) );"`
    Then the return code should be 0
    And STDOUT should be:
      """
      true
      """

    When I run `wp --context=cli eval "add_action( \"admin_init\", static function () { WP_CLI::warning( \"admin_init was triggered.\" ); } );"`
    Then the return code should be 0
    And STDERR should not contain:
      """
      admin_init was triggered.
      """

  Scenario: Admin context can be selected
    Given a WP install

    When I run `wp --context=admin eval "var_export( is_admin() );"`
    Then the return code should be 0
    And STDOUT should be:
      """
      true
      """

    When I run `wp --context=admin eval "var_export( function_exists( \"media_handle_upload\" ) );"`
    Then the return code should be 0
    And STDOUT should be:
      """
      true
      """

    When I run `wp eval --context=admin "add_action( \"admin_init\", static function () { WP_CLI::warning( \"admin_init was triggered.\" ); } );"`
    Then the return code should be 0
    And STDERR should not contain:
      """
      admin_init was triggered.
      """

  Scenario: No warnings for custom menu order in admin context.
    Given a WP install
    And a custom-menu-order.php file:
      """
      <?php
      WP_CLI::add_wp_hook( 'custom_menu_order', '__return_true' );
      """

    When I run `wp --require=custom-menu-order.php --context=auto plugin list`
    Then the return code should be 0
    And STDERR should be empty

  Scenario: Frontend context can be selected (and does nothing yet...)
    Given a WP install

    When I run `wp --context=frontend eval "var_export( is_admin() );"`
    Then the return code should be 0
    And STDOUT should be:
      """
      false
      """

    When I run `wp --context=frontend eval "var_export( function_exists( \"media_handle_upload\" ) );"`
    Then the return code should be 0
    And STDOUT should be:
      """
      true
      """

    When I run `wp --context=frontend eval "add_action( \"admin_init\", static function () { WP_CLI::warning( \"admin_init was triggered.\" ); } );"`
    Then the return code should be 0
    And STDERR should not contain:
      """
      admin_init was triggered.
      """

  Scenario: Auto context can be selected and changes environment based on command
    Given a WP install
    And a context-logger.php file:
      """
      <?php
      WP_CLI::add_hook(
          'before_run_command',
          static function () {
              $context = WP_CLI::get_runner()->context_manager->get_context();
              WP_CLI::log( "Current context: {$context}" );
          }
      );
      """

    When I run `wp --require=context-logger.php --context=auto post list`
    Then the return code should be 0
    And STDOUT should contain:
      """
      Current context: cli
      """

    When I run `wp --require=context-logger.php --context=auto plugin list`
    Then the return code should be 0
    And STDOUT should contain:
      """
      Current context: admin
      """

  Scenario: Admin context sets $pagenow based on the current command
    Given a WP install
    And a pagenow-logger.php file:
      """
      <?php
      WP_CLI::add_wp_hook(
          'admin_init',
          static function () {
              global $pagenow;
              WP_CLI::log( "pagenow: {$pagenow}" );
          }
      );
      """

    When I run `wp --require=pagenow-logger.php --context=admin eval ""`
    Then the return code should be 0
    And STDOUT should contain:
      """
      pagenow: wp-cli-fake-admin-file.php
      """

    When I run `wp --require=pagenow-logger.php --context=auto plugin list`
    Then the return code should be 0
    And STDOUT should contain:
      """
      pagenow: plugins.php
      """

    When I run `wp --require=pagenow-logger.php --context=auto theme list`
    Then the return code should be 0
    And STDOUT should contain:
      """
      pagenow: themes.php
      """

  Scenario: Unknown contexts throw an exception
    Given a WP install

    When I try `wp --context=nonsense post list`
    Then the return code should be 1
    And STDOUT should be empty
    And STDERR should contain:
      """
      Error: Unknown context 'nonsense'
      """

  Scenario: Bundled contexts can be filtered
    Given a WP install
    And a custom-contexts.php file:
      """
      <?php

      final class OverriddenAdminContext implements \WP_CLI\Context {
          public function process( $config ) {
              \WP_CLI::log( 'admin context was overridden' );
          }
      }

      final class CustomContext implements \WP_CLI\Context {
          public function process( $config ) {
              \WP_CLI::log( 'custom context was added' );
          }
      }

      WP_CLI::add_hook(
          'before_registering_contexts',
          static function ( $contexts ) {
              unset( $contexts['frontend'] );
              $contexts['admin']          = new OverriddenAdminContext();
              $contexts['custom_context'] = new CustomContext();
              return $contexts;
          }
      );
      """

    When I try `wp --require=custom-contexts.php --context=frontend post list`
    Then the return code should be 1
    And STDOUT should be empty
    And STDERR should contain:
      """
      Error: Unknown context 'frontend'
      """

    When I run `wp --require=custom-contexts.php --context=admin post list`
    Then the return code should be 0
    And STDOUT should contain:
      """
      admin context was overridden
      """

    When I run `wp --require=custom-contexts.php --context=custom_context post list`
    Then the return code should be 0
    And STDOUT should contain:
      """
      custom context was added
      """

  Scenario: Core wp-admin/admin.php with CRLF lines does not fail.
    Given a WP install
    And a modify-wp-admin.php file:
      """
      <?php
      $admin_php_file = file( __DIR__ . '/wp-admin/admin.php' );
      $admin_php_file = implode( "\r\n", array_map( 'trim', $admin_php_file ) );
      file_put_contents( __DIR__ . '/wp-admin/admin.php', $admin_php_file );
      unset( $admin_php_file );
      """

    When I run `wp --require=modify-wp-admin.php --context=admin eval "var_export( is_admin() );"`
    And STDOUT should be:
      """
      true
      """

  Scenario: Admin context can be configured to run as a specific user
    Given a WP install
    When I run `wp user create editor editor@example.com --role=editor --porcelain`
    And save STDOUT as {EDITOR_ID}
    Given a wp-cli.yml file:
      """
      user: editor
      """
    And a test.php file:
      """
      <?php
      function init_cb() {
          echo 'User ID in init: ';
          echo get_current_user_id() . "\n";
      }
      WP_CLI::add_wp_hook( 'init', 'init_cb' );

      function admin_init_cb() {
          echo 'User ID in admin_init: ';
          echo get_current_user_id() . "\n";
      }
      WP_CLI::add_wp_hook( 'admin_init', 'admin_init_cb' );
      """

    # There might be PHP warnings due to `header()` calls from
    # `send_frame_options_header()` and `wp_admin_headers()`.
    When I try `wp --require=test.php --context=admin eval ""`
    Then the return code should be 0
    And STDOUT should contain:
      """
      User ID in init: {EDITOR_ID}
      User ID in admin_init: {EDITOR_ID}
      """

  Scenario: Admin context resolves a super admin on multisite when no user is specified
    Given a WP multisite install
    And these setup commands:
      | command                                                                   |
      | wp user create anotheradmin anotheradmin@example.com --role=administrator |
      | wp eval "update_site_option( 'site_admins', array( 'anotheradmin' ) );"   |
    And I run `wp --context=admin eval "echo 'Current user: ' . wp_get_current_user()->user_login;"`
    Then STDOUT should contain:
      """
      Current user: anotheradmin
      """

  Scenario: Admin context resolves an administrator on single site when no user is specified
    Given a WP install
    When I run `wp --context=admin eval "echo 'User ID: ' . get_current_user_id();"`
    Then STDOUT should be:
      """
      User ID: 1
      """

  Scenario: Admin context emits error when no suitable admin user is found on multisite
    Given a WP multisite install
    And I run `wp eval "update_site_option( 'site_admins', array() );"`
    And I try `wp --context=admin eval "return;"`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No super admin user found. Specify one with --user=<login>.
      """

  Scenario: Admin context emits error when no administrator is found on single site
    Given a WP install
    When I run `wp user update 1 --role=subscriber`
    And I try `wp --context=admin eval "return;"`
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No administrator user found. Specify one with --user=<login>.
      """

  Scenario: Admin context throws an error for a non-existent user
    Given a WP install
    And a wp-cli.yml file:
      """
      user: non_existent_user
      """
    And a test.php file:
      """
      <?php
      function plugins_loaded_cb() {
          echo 'Before init';
      }
      WP_CLI::add_wp_hook( 'plugins_loaded', 'plugins_loaded_cb', PHP_INT_MAX );
      """
    When I try `wp --require=test.php --context=admin eval "echo get_current_user_id();"`
    Then the return code should be 1
    And STDOUT should not contain:
      """
      Before init
      """
    And STDERR should contain:
      """
      Error: Invalid user ID, email or login: 'non_existent_user'
      """

  Scenario: Admin context does not leave persistent session tokens behind
    Given a WP install
    And a session-tokens.php file:
      """
      <?php
      echo count( WP_Session_Tokens::get_instance( 1 )->get_all() ) . ' ' . ( wp_validate_auth_cookie( $_COOKIE[ AUTH_COOKIE ], 'auth' ) ?: 'invalid' );
      """

    When I run `wp --context=admin eval-file session-tokens.php`
    Then STDOUT should be:
      """
      1 1
      """

    When I run `wp plugin list`
    And I run `wp theme list`
    And I run `wp --context=admin eval "return;"`
    And I run `wp --context=admin eval '$m = WP_Session_Tokens::get_instance( 1 ); $t = $m->create( time() + 3600 ); $m->destroy( $t );'`
    And I run `wp eval "echo count( WP_Session_Tokens::get_instance( 1 )->get_all() );"`
    Then STDOUT should be:
      """
      0
      """

  Scenario: Admin context skips automatic admin_init update HTTP requests
    Given a WP install
    And a wp-content/mu-plugins/track-admin-http.php file:
      """php
      <?php
      add_filter(
          'pre_http_request',
          static function ( $pre, $args, $url ) {
              if ( false !== strpos( $url, 'api.wordpress.org' ) ) {
                  WP_CLI::warning( 'ADMIN_UPDATE_HTTP: ' . $url );
                  return [
                      'headers'  => [],
                      'body'     => '{}',
                      'response' => [ 'code' => 200, 'message' => 'OK' ],
                      'cookies'  => [],
                      'filename' => null,
                  ];
              }
              return $pre;
          },
          10,
          3
      );
      """

    When I run `wp --context=admin eval "echo is_admin() ? 'admin' : 'not-admin';"`
    Then STDOUT should be:
      """
      admin
      """
    And STDERR should not contain:
      """
      ADMIN_UPDATE_HTTP
      """

  Scenario: Admin context leaves the post-upgrade routine for a real admin request
    Given a WP install
    And a wp-content/plugins/book-post-type.php file:
      """
      <?php
      /**
       * Plugin Name: Book Post Type
       */
      add_action(
          'init',
          static function () {
              register_post_type(
                  'book',
                  [
                      'public' => true,
                      'has_archive' => true,
                  ]
              );
          }
      );
      add_action(
          'after_db_upgrade',
          static function () {
              WP_CLI::warning( 'after_db_upgrade was triggered.' );
          }
      );
      """
    And I run `wp plugin activate book-post-type`
    And I run `wp option update permalink_structure "/%postname%/"`
    And I run `wp eval "flush_rewrite_rules();"`
    And I run `wp option update db_upgraded 1`

    When I run `wp --skip-plugins plugin list`
    And I run `wp --skip-themes theme list`
    And I run `wp --context=admin eval "echo get_option( 'db_upgraded' );"`
    Then STDOUT should be:
      """
      1
      """
    And STDERR should not contain:
      """
      after_db_upgrade was triggered.
      """

    When I run `wp eval "echo preg_grep( '#^book/#', array_keys( get_option( 'rewrite_rules' ) ) ) ? 'book rules' : 'missing';"`
    Then STDOUT should be:
      """
      book rules
      """
