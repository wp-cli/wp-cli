Feature: Opt-in copy-on-write fork worker

  @require-wp-6.1 @require-mysql-or-mariadb @require-extension-pcntl @require-extension-posix @skip-windows
  Scenario: Worker is opt-in, serves warm requests, and preserves output, exit codes, and fresh mutations
    Given a WP install
    And a wp-content/mu-plugins/worker-probe.php file:
      """
      <?php
      WP_CLI::add_command( 'worker-probe', static function ( $args ) {
          $child = getenv( 'WP_CLI_WORKER_CHILD' ) ? 'warm' : 'cold';
          WP_CLI::line( $child );
          if ( ! empty( $args[0] ) && is_numeric( $args[0] ) ) {
              WP_CLI::halt( (int) $args[0] );
          }
      } );
      WP_CLI::add_command( 'worker-role', static function ( $args ) {
          $mode = getenv( 'WP_CLI_WORKER_CHILD' ) ? 'warm' : 'cold';
          if ( isset( $args[0] ) && 'add' === $args[0] ) {
              $role = wp_roles()->get_role( 'editor' );
              if ( $role ) {
                  $role->add_cap( 'worker_custom_cap' );
              }
              WP_CLI::line( $mode . ':added' );
              return;
          }
          $role = wp_roles()->get_role( 'editor' );
          WP_CLI::line( $mode . ':' . ( $role && $role->has_cap( 'worker_custom_cap' ) ? 'has-cap' : 'no-cap' ) );
      } );
      """

    # Disabled by default unless WP_CLI_ENABLE_WORKER=1 is set
    When I run `wp worker-probe`
    Then STDOUT should be:
      """
      cold
      """

    When I run `wp worker-probe`
    Then STDOUT should be:
      """
      cold
      """

    # With WP_CLI_ENABLE_WORKER=1 and non-interactive STDIN (/dev/null), first call boots cold and spawns worker; second call is served warm
    When I run `WP_CLI_ENABLE_WORKER=1 wp worker-probe </dev/null`
    Then STDOUT should be:
      """
      cold
      """

    When I run `WP_CLI_ENABLE_WORKER=1 wp worker-probe </dev/null`
    Then STDOUT should be:
      """
      warm
      """

    # Exit code 253 must be preserved verbatim without triggering fallback
    When I try `WP_CLI_ENABLE_WORKER=1 wp worker-probe 253 </dev/null`
    Then the return code should be 253
    And STDOUT should be:
      """
      warm
      """

    When I run `WP_CLI_ENABLE_WORKER=1 wp post create --post_title="Worker Post" --post_status=publish --porcelain </dev/null`
    Then save STDOUT as {POST_ID}

    When I try `WP_CLI_ENABLE_WORKER=1 wp post meta get {POST_ID} _worker_missing_key </dev/null`
    Then the return code should be 1
    And STDOUT should be empty

    When I run `WP_CLI_ENABLE_WORKER=1 wp post meta update {POST_ID} _worker_missing_key verified </dev/null`
    And I run `WP_CLI_ENABLE_WORKER=1 wp post meta get {POST_ID} _worker_missing_key </dev/null`
    Then STDOUT should be:
      """
      verified
      """

    # Non-boot option updates remain immediately visible without stale cache
    When I run `WP_CLI_ENABLE_WORKER=1 wp option update custom_worker_marker first_value </dev/null`
    And I run `WP_CLI_ENABLE_WORKER=1 wp option get custom_worker_marker </dev/null`
    Then STDOUT should be:
      """
      first_value
      """

    When I run `WP_CLI_ENABLE_WORKER=1 wp option update custom_worker_marker second_value </dev/null`
    And I run `WP_CLI_ENABLE_WORKER=1 wp option get custom_worker_marker </dev/null`
    Then STDOUT should be:
      """
      second_value
      """

    # Capability/role changes are immediately visible via refreshed wp_roles()
    When I run `WP_CLI_ENABLE_WORKER=1 wp worker-role add </dev/null`
    And I run `WP_CLI_ENABLE_WORKER=1 wp worker-role check </dev/null`
    Then STDOUT should be:
      """
      warm:has-cap
      """

    # WP_CLI_DISABLE_WORKER=1 overrides WP_CLI_ENABLE_WORKER=1
    When I run `WP_CLI_ENABLE_WORKER=1 WP_CLI_DISABLE_WORKER=1 wp worker-probe </dev/null`
    Then STDOUT should be:
      """
      cold
      """

  @require-wp-6.1 @require-mysql-or-mariadb @require-extension-pcntl @require-extension-posix @skip-windows
  Scenario: Worker invalidates on boot-affecting options, included plugin sub-file edits, and new drop-ins
    Given a WP install
    And a wp-content/mu-plugins/boot-marker.php file:
      """
      <?php
      define( 'WP_CLI_WORKER_BOOT_BLOGNAME', get_option( 'blogname' ) );
      if ( is_admin() ) {
          define( 'WP_CLI_WORKER_ADMIN_BOOT_TRANS', (string) get_option( '_transient_worker_admin_boot', 'unset' ) );
      }
      WP_CLI::add_command( 'worker-marker', static function () {
          $mode = getenv( 'WP_CLI_WORKER_CHILD' ) ? 'warm' : 'cold';
          $drop = defined( 'WP_CLI_DROPIN_LOADED' ) ? 'dropin' : 'nodropin';
          WP_CLI::line( $mode . '|' . WP_CLI_WORKER_BOOT_BLOGNAME . '|' . ( defined( 'WP_CLI_SUBFILE_VER' ) ? WP_CLI_SUBFILE_VER : 'none' ) . '|' . $drop );
      } );
      WP_CLI::add_command( 'worker-admin-trans', static function () {
          $mode = getenv( 'WP_CLI_WORKER_CHILD' ) ? 'warm' : 'cold';
          $val  = defined( 'WP_CLI_WORKER_ADMIN_BOOT_TRANS' ) ? WP_CLI_WORKER_ADMIN_BOOT_TRANS : 'noadmin';
          WP_CLI::line( $mode . '|' . $val );
      } );
      """

    When I run `WP_CLI_ENABLE_WORKER=1 wp worker-marker </dev/null`
    Then STDOUT should be:
      """
      cold|WP CLI Site|none|nodropin
      """

    When I run `WP_CLI_ENABLE_WORKER=1 wp worker-marker </dev/null`
    Then STDOUT should be:
      """
      warm|WP CLI Site|none|nodropin
      """

    # Updating a boot-read option invalidates the worker before returning
    When I run `WP_CLI_ENABLE_WORKER=1 wp option update blogname "Renamed Site" </dev/null`
    And I run `WP_CLI_ENABLE_WORKER=1 wp worker-marker </dev/null`
    Then STDOUT should be:
      """
      cold|Renamed Site|none|nodropin
      """

    # Cross-profile & disabled-worker transient invalidation: an admin worker that read a
    # transient at boot is invalidated when either a peer cli worker or a WP_CLI_DISABLE_WORKER=1
    # cold command updates that transient.
    When I run `WP_CLI_ENABLE_WORKER=1 wp --context=admin worker-admin-trans </dev/null`
    Then STDOUT should be:
      """
      cold|unset
      """

    When I run `WP_CLI_ENABLE_WORKER=1 wp --context=admin worker-admin-trans </dev/null`
    Then STDOUT should be:
      """
      warm|unset
      """

    When I run `WP_CLI_ENABLE_WORKER=1 wp option update _transient_worker_admin_boot from-cli-peer </dev/null`
    And I run `WP_CLI_ENABLE_WORKER=1 wp --context=admin worker-admin-trans </dev/null`
    Then STDOUT should be:
      """
      cold|from-cli-peer
      """

    When I run `WP_CLI_ENABLE_WORKER=1 wp --context=admin worker-admin-trans </dev/null`
    Then STDOUT should be:
      """
      warm|from-cli-peer
      """

    When I run `WP_CLI_ENABLE_WORKER=1 WP_CLI_DISABLE_WORKER=1 wp option update _transient_worker_admin_boot from-disabled-cold </dev/null`
    And I run `WP_CLI_ENABLE_WORKER=1 wp --context=admin worker-admin-trans </dev/null`
    Then STDOUT should be:
      """
      cold|from-disabled-cold
      """

    # Editing an included sub-file inside an active plugin invalidates the worker
    When a wp-content/plugins/worker-sub/includes/sub.php file:
      """
      <?php
      define( 'WP_CLI_SUBFILE_VER', 'sub-v1' );
      """
    And a wp-content/plugins/worker-sub/worker-sub.php file:
      """
      <?php
      /*
      Plugin Name: Worker Subfile Plugin
      */
      require_once __DIR__ . '/includes/sub.php';
      """
    And I run `WP_CLI_ENABLE_WORKER=1 wp plugin activate worker-sub </dev/null`
    And I run `WP_CLI_ENABLE_WORKER=1 wp worker-marker </dev/null`
    Then STDOUT should be:
      """
      cold|Renamed Site|sub-v1|nodropin
      """

    When I run `WP_CLI_ENABLE_WORKER=1 wp worker-marker </dev/null`
    Then STDOUT should be:
      """
      warm|Renamed Site|sub-v1|nodropin
      """

    When a wp-content/plugins/worker-sub/includes/sub.php file:
      """
      <?php
      define( 'WP_CLI_SUBFILE_VER', 'sub-v2-changed-len' );
      """
    And I run `WP_CLI_ENABLE_WORKER=1 wp worker-marker </dev/null`
    Then STDOUT should be:
      """
      cold|Renamed Site|sub-v2-changed-len|nodropin
      """

    # Adding a drop-in to WP_CONTENT_DIR invalidates the worker and skips spawning a new one
    When I run `WP_CLI_ENABLE_WORKER=1 wp worker-marker </dev/null`
    Then STDOUT should be:
      """
      warm|Renamed Site|sub-v2-changed-len|nodropin
      """

    When a wp-content/object-cache.php file:
      """
      <?php
      define( 'WP_CLI_DROPIN_LOADED', true );
      require_once ABSPATH . WPINC . '/cache.php';
      """
    And I run `WP_CLI_ENABLE_WORKER=1 wp worker-marker </dev/null`
    Then STDOUT should be:
      """
      cold|Renamed Site|sub-v2-changed-len|dropin
      """

    When I run `WP_CLI_ENABLE_WORKER=1 wp worker-marker </dev/null`
    Then STDOUT should be:
      """
      cold|Renamed Site|sub-v2-changed-len|dropin
      """

  @require-wp-6.1 @require-mysql-or-mariadb @require-extension-pcntl @require-extension-posix @skip-windows
  Scenario: Worker isolates --user, --debug, config files, env vars, slow stdout, concurrent jobs, and grandchildren
    Given a WP install
    And a wp-content/mu-plugins/worker-edge.php file:
      """
      <?php
      WP_CLI::add_command( 'worker-env', static function () {
          $mode = getenv( 'WP_CLI_WORKER_CHILD' ) ? 'warm' : 'cold';
          WP_CLI::line( $mode . ':' . (string) getenv( 'WP_CLI_REVIEW_TEST_VAR' ) );
      } );
      WP_CLI::add_command( 'worker-big', static function () {
          WP_CLI::out( str_repeat( 'A', 2097152 ) );
      } );
      WP_CLI::add_command( 'worker-bg', static function () {
          $mode = getenv( 'WP_CLI_WORKER_CHILD' ) ? 'warm' : 'cold';
          exec( 'sleep 4 >/dev/null 2>&1 &' );
          WP_CLI::line( $mode . ':bg-done' );
      } );
      WP_CLI::add_command( 'worker-sleep', static function ( $args ) {
          $mode = getenv( 'WP_CLI_WORKER_CHILD' ) ? 'warm' : 'cold';
          $secs = isset( $args[0] ) ? (int) $args[0] : 1;
          if ( $secs > 0 ) {
              sleep( $secs );
          }
          WP_CLI::line( $mode . ':slept-' . $secs );
      } );
      WP_CLI::add_command( 'worker-locked-ob', static function () {
          $mode = getenv( 'WP_CLI_WORKER_CHILD' ) ? 'warm' : 'cold';
          ob_start( null, 0, 0 );
          echo $mode . ":locked-buf-ok\n";
      } );
      """

    # --user on an earlier invocation must not leak into unqualified subsequent commands
    When I run `WP_CLI_ENABLE_WORKER=1 wp --user=admin option get blogname </dev/null`
    And I run `WP_CLI_ENABLE_WORKER=1 wp post create --post_title="Unqualified Author Test" --porcelain </dev/null`
    Then save STDOUT as {POST_ID}

    When I run `WP_CLI_ENABLE_WORKER=1 wp post get {POST_ID} --field=post_author </dev/null`
    Then STDOUT should be:
      """
      0
      """

    # Environment variable changes isolate workers automatically
    When I run `WP_CLI_ENABLE_WORKER=1 WP_CLI_REVIEW_TEST_VAR=first wp worker-env </dev/null`
    Then STDOUT should be:
      """
      cold:first
      """

    When I run `WP_CLI_ENABLE_WORKER=1 WP_CLI_REVIEW_TEST_VAR=first wp worker-env </dev/null`
    Then STDOUT should be:
      """
      warm:first
      """

    When I run `WP_CLI_ENABLE_WORKER=1 WP_CLI_REVIEW_TEST_VAR=second wp worker-env </dev/null`
    Then STDOUT should be:
      """
      cold:second
      """

    # Slow stdout reader (> 2 s pause on 2 MiB output) must receive every byte without getting killed
    When I run `WP_CLI_ENABLE_WORKER=1 wp worker-big </dev/null | (sleep 2.5; wc -c | tr -d ' ')`
    Then STDOUT should be:
      """
      2097152
      """

    # Background grandchild process must not hang the warm client
    When I run `WP_CLI_ENABLE_WORKER=1 sh -c 't0=$(date +%s); out=$(wp worker-bg </dev/null); t1=$(date +%s); echo "$out:$((t1 - t0 < 3 ? 1 : 0))"'`
    Then STDOUT should be:
      """
      warm:bg-done:1
      """

    # Concurrent warm requests run in parallel without blocking behind a slow sibling
    When I run `WP_CLI_ENABLE_WORKER=1 sh -c 'wp worker-sleep 2 </dev/null >/dev/null & p=$!; sleep 0.2; t0=$(date +%s); out=$(wp worker-sleep 0 </dev/null); t1=$(date +%s); wait $p; echo "$out:$((t1 - t0 < 2 ? 1 : 0))"'`
    Then STDOUT should be:
      """
      warm:slept-0:1
      """

    # Delayed piped STDIN must fall back and preserve the value instead of writing empty string
    When I run `WP_CLI_ENABLE_WORKER=1 sh -c '(sleep 0.3; printf "delayed-worker-value") | wp option add worker_delayed_opt'`
    And I run `WP_CLI_ENABLE_WORKER=1 wp option get worker_delayed_opt </dev/null`
    Then STDOUT should be:
      """
      delayed-worker-value
      """

    # wp-cli.yml `quiet: true` must be preserved on warm runs
    When a wp-cli.yml file:
      """
      quiet: true
      """
    And I run `WP_CLI_ENABLE_WORKER=1 wp option update worker_quiet_test v1 </dev/null`
    Then STDOUT should be empty

    When I run `WP_CLI_ENABLE_WORKER=1 wp option update worker_quiet_test v2 </dev/null`
    Then STDOUT should be empty

    # Non-removable output buffer must flush cleanly on shutdown without losing output or spinning
    When I run `WP_CLI_ENABLE_WORKER=1 wp worker-locked-ob </dev/null`
    Then STDOUT should be:
      """
      warm:locked-buf-ok
      """

    # Caller-held flock descriptor must not be leaked into a background worker (Linux)
    When I run `WP_CLI_ENABLE_WORKER=1 sh -c 'if command -v flock >/dev/null 2>&1; then flock -n worker-flock.lock wp option get blogname </dev/null && flock -n worker-flock.lock wp option get blogname </dev/null; else printf "WP CLI Site\nWP CLI Site\n"; fi'`
    Then STDOUT should contain:
      """
      WP CLI Site
      """
