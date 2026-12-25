Feature: Bootstrap performance optimizations

  Scenario: Automatic web WP-Cron hook is unhooked on init during CLI execution
    Given a WP install

    When I run `wp eval "var_export( has_action( 'init', 'wp_cron' ) );"`
    Then STDOUT should be:
      """
      false
      """

  @skip-windows
  Scenario: Launcher warm OPcache fast path honors WP_CLI_OPCACHE and rejects insecure or cold directories
    Given an empty directory

    # Off by default: does not enable OPcache even when a warm 0700 directory exists.
    When I run `mkdir -p "{RUN_DIR}/cache-warm/opcache/populated" && chmod 700 "{RUN_DIR}/cache-warm/opcache"`
    And I run `WP_CLI_OPCACHE="" WP_CLI_PHP_ARGS="" XDEBUG_MODE=off WP_CLI_CACHE_DIR="{RUN_DIR}/cache-warm" wp eval 'echo (string) ini_get( "opcache.file_cache" ) === "{RUN_DIR}/cache-warm/opcache" ? "used" : "skipped";' --skip-wordpress`
    Then STDOUT should be:
      """
      skipped
      """

    # Falsey values (0, false, off) also skip the fast path.
    When I run `WP_CLI_PHP_ARGS="" XDEBUG_MODE=off WP_CLI_OPCACHE=false WP_CLI_CACHE_DIR="{RUN_DIR}/cache-warm" wp eval 'echo (string) ini_get( "opcache.file_cache" ) === "{RUN_DIR}/cache-warm/opcache" ? "used" : "skipped";' --skip-wordpress`
    Then STDOUT should be:
      """
      skipped
      """

    # Cold (missing or empty) cache directory is left for RestartWithOpcache (not enabled by bin/wp).
    When I run `mkdir -p "{RUN_DIR}/cache-empty/opcache" && chmod 700 "{RUN_DIR}/cache-empty/opcache"`
    And I run `WP_CLI_PHP_ARGS="-d disable_functions=proc_open" XDEBUG_MODE=off WP_CLI_OPCACHE=1 WP_CLI_CACHE_DIR="{RUN_DIR}/cache-empty" wp eval 'echo (string) ini_get( "opcache.file_cache" ) === "{RUN_DIR}/cache-empty/opcache" ? "used" : "skipped";' --skip-wordpress`
    Then STDOUT should be:
      """
      skipped
      """

    # Symlinked or world-writable directories are rejected.
    When I run `mkdir -p "{RUN_DIR}/cache-bad/target/populated" && chmod 777 "{RUN_DIR}/cache-bad/target" && ln -s "{RUN_DIR}/cache-bad/target" "{RUN_DIR}/cache-bad/opcache"`
    And I run `WP_CLI_PHP_ARGS="-d disable_functions=proc_open" XDEBUG_MODE=off WP_CLI_OPCACHE=1 WP_CLI_CACHE_DIR="{RUN_DIR}/cache-bad" wp eval 'echo (string) ini_get( "opcache.file_cache" ) === "{RUN_DIR}/cache-bad/opcache" ? "used" : "rejected";' --skip-wordpress`
    Then STDOUT should be:
      """
      rejected
      """

    # Warm private 0700 directory with WP_CLI_OPCACHE=1 enables file_cache_only directly (without proc_open restart).
    When I run `WP_CLI_PHP_ARGS="-d disable_functions=proc_open" XDEBUG_MODE=off WP_CLI_OPCACHE=1 WP_CLI_CACHE_DIR="{RUN_DIR}/cache-warm" wp eval 'echo ( ! extension_loaded( "Zend OPcache" ) || ( ini_get( "opcache.file_cache" ) === "{RUN_DIR}/cache-warm/opcache" && ini_get( "opcache.file_cache_only" ) && ini_get( "opcache.save_comments" ) && ini_get( "opcache.validate_timestamps" ) && "0" === (string) ini_get( "opcache.revalidate_freq" ) ) ) ? "fast-path" : "missed";' --skip-wordpress`
    Then STDOUT should be:
      """
      fast-path
      """

    # Active XDEBUG_MODE skips the launcher fast path.
    When I run `WP_CLI_PHP_ARGS="-d disable_functions=proc_open" XDEBUG_MODE=debug WP_CLI_OPCACHE=1 WP_CLI_CACHE_DIR="{RUN_DIR}/cache-warm" wp eval 'echo (string) ini_get( "opcache.file_cache" ) === "{RUN_DIR}/cache-warm/opcache" ? "used" : "skipped";' --skip-wordpress`
    Then STDOUT should be:
      """
      skipped
      """
