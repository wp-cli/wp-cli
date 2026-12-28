Feature: Create shortcuts to specific WordPress installs

  Scenario: Alias for a path to a specific WP installation
    Given a WP installation in 'foo'
    And I run `mkdir bar`
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      """

    When I try `wp core is-installed`
    Then STDERR should contain:
      """
      Error: This does not seem to be a WordPress installation.
      """
    And the return code should be 1

    When I run `wp @foo core is-installed`
    Then the return code should be 0

    When I run `wp @foo core is-installed` from 'bar'
    Then the return code should be 0

  Scenario: Error when invalid alias provided
    Given an empty directory

    When I try `wp @test option get home`
    Then STDERR should be:
      """
      Error: Alias 'test' not found.
      """

  Scenario: Provide suggestion when invalid alias is provided
    Given an empty directory
    And a wp-cli.yml file:
      """
      @test2:
        path: foo
      """

    When I try `wp @test option get home`
    Then STDERR should be:
      """
      Error: Alias 'test' not found.
      Did you mean 'test2'?
      """

  Scenario: Support global params alongside alias-defined params
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      """

    When I run `wp @foo option get home`
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `wp @foo option get home --path=foo`
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `wp @foo eval "echo get_current_user_id();" --user=admin`
    Then STDOUT should be:
      """
      1
      """

    Given a wp-cli.yml file:
      """
      @foo:
        path: foo
        user: admin
      """

    When I run `wp @foo eval "echo get_current_user_id();"`
    Then STDOUT should be:
      """
      1
      """

    When I run `wp @foo eval "echo get_current_user_id();" --user=admin`
    Then STDOUT should be:
      """
      1
      """

  Scenario: CLI arguments take precedence over differing alias-defined configuration
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
        user: admin
      @bar:
        path: bar
      """

    When I run `wp @bar option update home "https://bar.example.com"`
    And I run `wp @foo option get home --path=bar`
    Then STDOUT should be:
      """
      https://bar.example.com
      """

    When I run `wp @foo user create editor editor@example.com --role=editor --porcelain`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp @foo eval "echo get_current_user_id();" --user=editor`
    Then STDOUT should be:
      """
      2
      """

  Scenario: Support global params specific to the WordPress install, not WP-CLI generally
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
        debug: true
      """

    When I run `wp @foo option get home`
    Then STDOUT should be:
      """
      https://example.com
      """
    And STDERR should be empty

  Scenario: List available aliases
    Given an empty directory
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      """

    When I run `wp eval --skip-wordpress "echo \WP_CLI\Path::normalize( DIRECTORY_SEPARATOR === '/' ? realpath( getcwd() ) : getcwd() );"`
    Then save STDOUT as {TEST_DIR}

    When I run `wp cli alias list`
    Then STDOUT should be YAML containing:
      """
      @all: Run command against every registered alias.
      @foo:
        path: {TEST_DIR}/foo
      """

    When I try `wp cli aliases`
    Then STDOUT should be YAML containing:
      """
      @all: Run command against every registered alias.
      @foo:
        path: {TEST_DIR}/foo
      """
    And STDERR should contain:
      """
      The 'wp cli aliases' syntax is deprecated and will be removed in WP-CLI 4.0. Use 'wp cli alias list' instead.
      """

    When I run `wp cli alias list --format=json`
    Then STDOUT should be JSON containing:
      """
      {"@all":"Run command against every registered alias.","@foo":{"path":"{TEST_DIR}/foo"}}
      """

    When I run `wp cli alias list --format=plaintext`
    Then STDOUT should match /^array \s*\(/
    And STDOUT should contain:
      """
      '@foo' =>
      """

    When I try `wp cli aliases --format=json`
    Then STDOUT should be JSON containing:
      """
      {"@all":"Run command against every registered alias.","@foo":{"path":"{TEST_DIR}/foo"}}
      """
    And STDERR should contain:
      """
      The 'wp cli aliases' syntax is deprecated and will be removed in WP-CLI 4.0. Use 'wp cli alias list' instead.
      """

  Scenario: Get alias information
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host:/path/to/wordpress
      """

    When I run `wp cli alias get @foo`
    Then STDOUT should be:
      """
      ssh: user@host:/path/to/wordpress
      """

    When I try `wp cli alias get @someotherfoo`
    Then STDERR should be:
      """
      Error: No alias found with key '@someotherfoo'.
      """

    When I run `wp cli alias get @foo --field=ssh`
    Then STDOUT should be:
      """
      user@host:/path/to/wordpress
      """

    When I try `wp cli alias get @foo --field=user`
    Then STDERR should be:
      """
      Error: The 'user' property does not exist for '@foo'.
      """

  @skip-windows @skip-macos
  Scenario: Adds proxyjump to ssh command
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host:/path/to/wordpress
        proxyjump: proxyhost
      """

    When I try `wp @foo --debug --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh -J 'proxyhost' -T -vvv
      """

  @skip-windows @skip-macos
  Scenario: Adds key to ssh command
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host:/path/to/wordpress
        key: identityfile.key
      """

    When I try `wp @foo --debug --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh -i 'identityfile.key' -T -vvv
      """

  @skip-windows @skip-macos
  Scenario: Adds ssh_config to ssh command
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host:/path/to/wordpress
        ssh_config: /path/to/ssh/config
      """

    When I try `wp @foo --debug --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh -F '/path/to/ssh/config' -T -vvv
      """

  Scenario: SSH alias with leading hyphen in proxyjump should error
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @badproxy:
        ssh: user@host:/path/to/wordpress
        proxyjump: -oProxyCommand=id
      """
    When I try `wp @badproxy cli info`
    Then STDERR should contain:
      """
      Error: Invalid SSH proxyjump: value cannot start with a hyphen.
      """
    And the return code should be 1

  Scenario: SSH alias with a non-string key should error
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @badkey:
        ssh: user@host:/path/to/wordpress
        key:
          - identityfile.key
      """
    When I try `wp @badkey cli info`
    Then STDERR should contain:
      """
      Error: Invalid SSH key: value must be a string.
      """
    And the return code should be 1

  @skip-windows @skip-macos
  Scenario: Vagrant SSH disables strict host key checking
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: vagrant
      """

    When I try `wp @foo --debug --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o BatchMode=yes -T -vvv '' 'WP_CLI_SSH_RUN=1 wp --debug --version'
      """

  Scenario: Alias can opt out of root-level ssh configuration
    Given an empty directory
    And a wp-cli.yml file:
      """
      ssh: docker:user@wordpress
      @local:
        ssh: false
      """
    When I try `wp @local --debug --version`
    Then STDERR should not contain:
      """
      Running SSH command:
      """

  @skip-windows @skip-macos
  Scenario: Explicit CLI --ssh flag overrides alias ssh and root ssh
    Given an empty directory
    And a wp-cli.yml file:
      """
      ssh: docker:root@wordpress
      @foo:
        ssh: docker:alias@wordpress
      """
    When I try `WP_CLI_DOCKER_NO_INTERACTIVE=1 wp @foo --debug --ssh=docker:cli@wordpress --version`
    Then STDERR should contain:
      """
      Running SSH command: docker exec --user 'cli' 'wordpress' sh -c
      """

  @skip-windows @skip-macos
  Scenario: Relative-path alias with inherited root ssh preserves relative path
    Given an empty directory
    And a wp-cli.yml file:
      """
      ssh: docker:user@wordpress
      @foo:
        path: relative/path
      """
    When I try `WP_CLI_DOCKER_NO_INTERACTIVE=1 wp @foo --debug --version`
    Then STDERR should contain:
      """
      --workdir 'relative/path'
      """

  @skip-windows @skip-macos
  Scenario: Alias inherits root-level proxyjump, key, and ssh_config defaults
    Given an empty directory
    And a wp-cli.yml file:
      """
      ssh: user@host
      proxyjump: rootjump
      key: rootkey.key
      ssh_config: /root/ssh_config
      @foo:
        path: /other/path
      """
    When I try `wp @foo --debug --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh -F '/root/ssh_config' -J 'rootjump' -i 'rootkey.key' -T -vvv 'user@host' 'WP_CLI_SSH_RUN=1 env WP_CLI_RUNTIME_ALIAS=
      """

  @skip-windows @skip-macos
  Scenario: SSH alias expands tilde in path
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host:~/sites/example.com/www
      """

    When I try `wp @foo --debug --version`
    Then STDERR should contain:
      """
      'cd ~/
      """
    And STDERR should contain:
      """
      sites/example.com/www
      """

  @skip-windows @skip-macos
  Scenario: Connection-specific properties are not passed to remote WP-CLI
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host:/path/to/wordpress
        proxyjump: proxyhost
        key: identityfile.key
      """

    When I try `wp @foo --debug --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh -J 'proxyhost' -i 'identityfile.key' -T -vvv
      """
    And STDERR should not contain:
      """
      WP_CLI_RUNTIME_ALIAS
      """

  @skip-windows @skip-macos
  Scenario: WordPress-specific properties are passed to remote WP-CLI
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host:/path/to/wordpress
        user: admin
        path: /var/www/html
      """

    When I try `wp @foo --debug core version`
    Then STDERR should contain:
      """
      WP_CLI_RUNTIME_ALIAS
      """
    And STDERR should contain:
      """
      @foo
      """

  @skip-windows @skip-macos
  Scenario: SSH commands should not be double-escaped
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host:/path/to/wordpress
      """

    When I try `wp @foo plugin list --debug`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'user@host' 'cd '\''/path/to/wordpress'\''; WP_CLI_SSH_RUN=1 wp plugin list --debug'
      """

  @skip-windows @skip-macos
  Scenario: SSH commands correctly escape arguments with spaces
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host:/path/to/wordpress
      """

    When I try `wp @foo post create --post_title=My Title --debug`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'user@host' 'cd '\''/path/to/wordpress'\''; WP_CLI_SSH_RUN=1 wp post create --post_title=My Title
      """

  @skip-windows @skip-macos
  Scenario: SSH commands keep arguments that look like an alias
    Given an empty directory
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host:/path/to/wordpress
      @local:
        path: /path/to/local
      """

    When I try `wp @foo option update twitter_handle @mybrand --debug`
    Then STDERR should contain:
      """
      WP_CLI_SSH_RUN=1 wp option update twitter_handle '\''@mybrand'\'' --debug'
      """

    When I try `wp @foo option update note "run with --alias=foo" --debug`
    Then STDERR should contain:
      """
      WP_CLI_SSH_RUN=1 wp option update note '\''run with --alias=foo'\'' --debug'
      """

    When I try `wp @local option update twitter_handle @mybrand --alias=foo --debug`
    Then STDERR should contain:
      """
      WP_CLI_SSH_RUN=1 wp option update twitter_handle '\''@mybrand'\'' --debug'
      """
    And STDERR should not contain:
      """
      WP_CLI_SSH_RUN=1 wp @local
      """

  @skip-windows @skip-macos
  Scenario: SSH command uses custom binary specified in alias
    Given an empty directory
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host:/path/to/wordpress
        ssh-binary: /home/bin/wp
      @bar:
        ssh: user@host:/path/to/wordpress
        ssh-binary: php /home/wp-cli.phar
      """

    When I try `wp @foo plugin list --debug`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'user@host' 'cd '\''/path/to/wordpress'\''; WP_CLI_SSH_RUN=1 /home/bin/wp plugin list --debug'
      """

    When I try `wp @bar plugin list --debug`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'user@host' 'cd '\''/path/to/wordpress'\''; WP_CLI_SSH_RUN=1 php /home/wp-cli.phar plugin list --debug'
      """

  @skip-windows @skip-macos
  Scenario: Blank alias or runtime ssh-binary falls back to the global ssh-binary
    Given an empty directory
    And a wp-cli.yml file:
      """
      ssh-binary: /global/bin/wp
      @foo:
        ssh: user@host:/path/to/wordpress
        ssh-binary: ""
      """

    When I try `wp @foo plugin list --debug`
    Then STDERR should contain:
      """
      WP_CLI_SSH_RUN=1 /global/bin/wp plugin list --debug'
      """

    When I try `wp @foo plugin list --ssh-binary= --debug`
    Then STDERR should contain:
      """
      WP_CLI_SSH_RUN=1 /global/bin/wp plugin list
      """

  @skip-windows @skip-macos
  Scenario: Uses env command for runtime alias with separate path line
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host
        path: /path/to/wordpress
      """

    When I try `wp @foo --debug --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'user@host' 'WP_CLI_SSH_RUN=1 env WP_CLI_RUNTIME_ALIAS=
      """
    And STDERR should contain:
      """
      wp @foo
      """

  @skip-windows @skip-macos
  Scenario: Uses env command for runtime alias when --alias is not the first argument
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host
        path: /path/to/wordpress
      aliases:
        "foo;bar":
          ssh: user@host
          path: /path/to/other
      """

    When I try `wp option get home --alias=foo --debug`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'user@host' 'WP_CLI_SSH_RUN=1 env WP_CLI_RUNTIME_ALIAS='\''{"@foo":{"path":"\/path\/to\/wordpress"}}'\'' wp @foo option get home --debug'
      """

    When I try `wp --debug --alias=foo option get home`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'user@host' 'WP_CLI_SSH_RUN=1 env WP_CLI_RUNTIME_ALIAS='\''{"@foo":{"path":"\/path\/to\/wordpress"}}'\'' wp @foo --debug option get home'
      """

    When I try `wp option get home --alias="foo;bar" --debug`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'user@host' 'WP_CLI_SSH_RUN=1 wp option get home --debug'
      """

    Given a newline-alias.sh file:
      """
      WP_CLI_RUNTIME_ALIAS='{"@foo\n":{"ssh":"user@host","path":"/path/to/wordpress"}}' wp option get home --alias="foo
      " --debug
      """
    When I try `sh newline-alias.sh`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'user@host' 'WP_CLI_SSH_RUN=1 wp option get home --debug'
      """

  @skip-windows @skip-macos
  Scenario: Runtime alias is forwarded when --alias does not come first
    Given an empty directory
    And a wp-cli.yml file:
      """
      @prod:
        ssh: user@host
        path: /path/to/production
      """

    When I try `wp --ssh-binary=/remote/wp --alias=prod --debug --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'user@host' 'WP_CLI_SSH_RUN=1 env WP_CLI_RUNTIME_ALIAS=
      """
    And STDERR should contain:
      """
      \/path\/to\/production
      """
    And STDERR should contain:
      """
      /remote/wp @prod --debug --version'
      """

  @skip-windows @skip-macos
  Scenario: Arguments after the end-of-options delimiter are forwarded unchanged
    Given an empty directory
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host:/path/to/wordpress
      """

    When I try `wp @foo option update example --debug -- --ssh-binary=literal @bar --alias=baz`
    Then STDERR should contain:
      """
      WP_CLI_SSH_RUN=1 wp option update example --debug -- --ssh-binary=literal '\''@bar'\'' --alias=baz'
      """

  @skip-windows @skip-macos
  Scenario: Two aliases with same SSH host but different paths generate different remote commands
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @prod:
        ssh: user@host
        path: /path/to/production
      @staging:
        ssh: user@host
        path: /path/to/staging
      """

    When I try `wp @prod --debug --version`
    Then STDERR should contain:
      """
      \/path\/to\/production
      """
    And STDERR should not contain:
      """
      \/path\/to\/staging
      """

    When I try `wp @staging --debug --version`
    Then STDERR should contain:
      """
      \/path\/to\/staging
      """
    And STDERR should not contain:
      """
      \/path\/to\/production
      """

  @skip-windows @skip-macos
  Scenario: Properly escapes single quotes in runtime alias path
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: user@host
        path: /path/to/user's/wordpress
      """

    When I try `wp @foo --debug --version`
    Then STDERR should contain:
      """
      Running SSH command: ssh -T -vvv 'user@host' 'WP_CLI_SSH_RUN=1 env WP_CLI_RUNTIME_ALIAS=
      """
    And STDERR should contain:
      """
      \/path\/to\/user'\''\'\'''\''s\/wordpress
      """

  Scenario: Add an alias
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: wpcli@wp-cli.org:2222
      """

    When I run `wp cli alias add @dev --set-user=wpcli --set-path=/path/to/wordpress --config=project`
    Then STDOUT should be:
      """
      Success: Added 'dev' alias.
      """
    When I run `wp cli alias list`
    Then STDOUT should be YAML containing:
      """
      @all: Run command against every registered alias.
      @foo:
        ssh: wpcli@wp-cli.org:2222
      @dev:
        user: wpcli
        path: /path/to/wordpress
      """

    When I try `wp cli alias add @something --config=project`
    Then STDERR should be:
      """
      Error: No valid arguments passed.
      """

    When I try `wp cli alias add @something --set-user= --config=project`
    Then STDERR should be:
      """
      Error: No value passed to arguments.
      """

    When I try `wp cli alias add @something --set-path=/new/path --grouping=foo,dev --config=project`
    Then STDERR should be:
      """
      Error: --grouping argument works alone. Found invalid arg(s) 'set-path'.
      """

  Scenario: Delete an alias
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        ssh: foo@bar:/path/to/wordpress
      @dev:
        ssh: user@hostname:/path/to/wordpress
      """

    When I run `wp cli alias delete @dev --config=project`
    Then STDOUT should be:
      """
      Success: Deleted 'dev' alias.
      """
    When I run `wp cli alias list`
    Then STDOUT should be YAML containing:
      """
      @all: Run command against every registered alias.
      @foo:
        ssh: foo@bar:/path/to/wordpress
      """
    When I try `wp cli alias delete @dev`
    Then STDERR should be:
      """
      Error: No alias found with key '@dev'.
      """

    When I try `wp cli alias update @foo`
    Then STDERR should be:
      """
      Error: No valid arguments passed.
      """

  Scenario: Update an alias
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @foo:
        user: wpcli
      @foopath:
        path: /home/wpcli/sites/wpcli
      @foogroup:
        - @foo
        - @foopath
      """

    When I run `wp cli alias update @foo --set-user=newuser --config=project`
    Then STDOUT should be:
      """
      Success: Updated 'foo' alias.
      """
    When I run `wp cli alias list`
    Then STDOUT should be YAML containing:
      """
      @all: Run command against every registered alias.
      @foo:
        user: newuser
      @foopath:
        path: /home/wpcli/sites/wpcli
      @foogroup:
        - @foo
        - @foopath
      """
    When I try `wp cli alias update @otherfoo --set-ssh=foo@host --set-path=/some/path`
    Then STDERR should be:
      """
      Error: No alias found with key '@otherfoo'.
      """

    When I try `wp cli alias update @foogroup --set-ssh=foo@host`
    Then STDERR should be:
      """
      Error: Trying to update group alias with invalid arguments.
      """

    When I try `wp cli alias update @foo --grouping=foo@host --set-user=wpcli`
    Then STDERR should be:
      """
      Error: --grouping argument works alone. Found invalid arg(s) 'set-user'.
      """

    When I try `wp cli alias update @foo --grouping=foo@host`
    Then STDERR should be:
      """
      Error: Trying to update simple alias with invalid --grouping argument.
      """

    When I try `wp cli alias update @foo --set-path=/new/path`
    Then STDOUT should be:
      """
      Success: Updated 'foo' alias.
      """

    When I run `wp cli alias list`
    Then STDOUT should be YAML containing:
      """
      @all: Run command against every registered alias.
      @foo:
        user: newuser
        path: /new/path
      @foopath:
        path: /home/wpcli/sites/wpcli
      @foogroup:
        - @foo
        - @foopath
      """

  Scenario: Defining a project alias completely overrides a global alias
    Given a WP installation in 'foo'
    And a config.yml file:
      """
      @foo:
        path: foo
      """

    When I run `WP_CLI_CONFIG_PATH=config.yml wp @foo option get home`
    Then STDOUT should be:
      """
      https://example.com
      """

    Given a wp-cli.yml file:
      """
      @foo:
        path: none-existent-install
      """
    When I try `WP_CLI_CONFIG_PATH=config.yml wp @foo option get home`
    Then STDERR should contain:
      """
      Error: This does not seem to be a WordPress installation.
      """

  Scenario: Use a group of aliases to run a command against multiple installs
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @both:
        - @foo
        - @bar
      @invalid:
        - @foo
        - @baz
      @foo:
        path: foo
      @bar:
        path: bar
      """

    When I run `wp @foo option update home "http://apple.com"`
    And I run `wp @foo option get home`
    Then STDOUT should contain:
      """
      http://apple.com
      """

    When I run `wp @bar option update home "http://google.com"`
    And I run `wp @bar option get home`
    Then STDOUT should contain:
      """
      http://google.com
      """

    When I try `wp @invalid option get home`
    Then STDERR should be:
      """
      Error: Group '@invalid' contains one or more invalid aliases: @baz
      """

    When I run `wp @both option get home`
    Then STDOUT should be:
      """
      @foo
      http://apple.com
      @bar
      http://google.com
      """

    When I run `wp @both option get home --quiet`
    Then STDOUT should be:
      """
      http://apple.com
      http://google.com
      """

  Scenario: Group aliases keep arguments that look like an alias
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      @both:
        - @foo
        - @bar
      """

    When I run `wp @both option update twitter_handle @mybrand`
    And I run `wp @both option get twitter_handle`
    Then STDOUT should be:
      """
      @foo
      @mybrand
      @bar
      @mybrand
      """

  Scenario: Register '@all' alias for running on one or more aliases
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      """

    When I run `wp @foo option update home "http://apple.com"`
    And I run `wp @foo option get home`
    Then STDOUT should contain:
      """
      http://apple.com
      """

    When I run `wp @bar option update home "http://google.com"`
    And I run `wp @bar option get home`
    Then STDOUT should contain:
      """
      http://google.com
      """

    When I run `wp @all option get home`
    Then STDOUT should be:
      """
      @foo
      http://apple.com
      @bar
      http://google.com
      """

    When I run `wp @all option get home --quiet`
    Then STDOUT should be:
      """
      http://apple.com
      http://google.com
      """

  Scenario: Running '@all' does not run group members twice
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      @both:
        - @foo
        - @bar
      """

    When I run `wp @all eval "echo 'output-from-alias' . PHP_EOL;"`
    Then STDOUT should be:
      """
      @foo
      output-from-alias
      @bar
      output-from-alias
      """

  Scenario: Running '@all' reports invalid members of a skipped group
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      @both:
        - @foo
        - @missing
      """

    When I try `wp @all eval "echo 'output-from-alias' . PHP_EOL;"`
    Then STDOUT should be:
      """
      @foo
      output-from-alias
      @bar
      output-from-alias
      """
    And STDERR should contain:
      """
      Warning: Group '@both' contains one or more invalid aliases: @missing
      """

  Scenario: Don't register '@all' when its already set
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @all:
        path: foo
      @bar:
        path: bar
      """

    When I run `wp @all option get home | wc -l | tr -d ' '`
    Then STDOUT should be:
      """
      1
      """

  Scenario: Error when '@all' is used without aliases defined
    Given an empty directory

    When I try `wp @all option get home`
    Then STDERR should be:
      """
      Error: Cannot use 'all' when no aliases are registered.
      """

  Scenario: Alias for a subsite of a multisite install
    Given a WP multisite subdomain installation
    And a wp-cli.yml file:
      """
      url: https://example.com
      @subsite:
        url: https://subsite.example.com
      """

    When I run `wp site create --slug=subsite`
    Then STDOUT should not be empty

    When I run `wp option get siteurl`
    Then STDOUT should be:
      """
      https://example.com
      """

    # TODO: The HTTPS default is currently not forwarded to subsite creation.
    When I run `wp @subsite option get siteurl`
    Then STDOUT should be:
      """
      http://subsite.example.com
      """

    When I run `wp @subsite option get siteurl --url=http://subsite.example.com`
    Then STDOUT should be:
      """
      http://subsite.example.com
      """

    When I run `wp @subsite option get siteurl --url=https://example.com`
    Then STDOUT should be:
      """
      https://example.com
      """

  Scenario: Global parameters should be passed to grouped aliases
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      @foobar:
        - @foo
        - @bar
      """

    When I try `wp core is-installed --allow-root --debug`
    Then STDERR should contain:
      """
      Error: This does not seem to be a WordPress installation.
      """
    And STDERR should contain:
      """
      core is-installed --allow-root --debug
      """
    And the return code should be 1

    When I try `wp @foo core is-installed --allow-root --debug`
    Then the return code should be 0
    And STDERR should contain:
      """
      @foo core is-installed --allow-root --debug
      """

    When I try `wp @bar core is-installed --allow-root --debug` from 'bar'
    Then the return code should be 0
    And STDERR should contain:
      """
      @bar core is-installed --allow-root --debug
      """

    When I try `wp @foobar core is-installed --allow-root --debug`
    Then the return code should be 0
    And STDERR should contain:
      """
      @foobar core is-installed --allow-root --debug
      """
    And STDERR should contain:
      """
      --alias=foo core is-installed --allow-root --debug
      """
    And STDERR should contain:
      """
      --alias=bar core is-installed --allow-root --debug
      """

  @skip-windows
  Scenario Outline: Check that proc_open() and proc_close() aren't disabled for grouped aliases
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      @foobar:
        - @foo
        - @bar
      """

    When I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--ddisable_functions=<func>} @foobar core is-installed`
    Then STDERR should contain:
      """
      Error: Cannot do 'group alias': The PHP functions `proc_open()` and/or `proc_close()` are disabled
      """
    And the return code should be 1

    Examples:
      | func       |
      | proc_open  |
      | proc_close |

  Scenario: An alias is a group of aliases
    Given a WP install
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      @both:
       - @foo
       - @bar
      """

    When I try `wp cli alias is-group @both`
    Then the return code should be 0

  Scenario: An alias is not a group of aliases
    Given a WP install
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      """

    When I try `wp cli alias is-group @foo`
    Then the return code should be 1

  Scenario: Automatically add "@" prefix to an alias
    Given a WP install
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      """

    When I run `wp cli alias add hello --set-path=/path/to/wordpress`
    Then STDOUT should be:
      """
      Success: Added 'hello' alias.
      """

    When I run `wp eval --skip-wordpress "echo \WP_CLI\Path::normalize( DIRECTORY_SEPARATOR === '/' ? realpath( getcwd() ) : getcwd() );"`
    Then save STDOUT as {TEST_DIR}

    When I run `wp cli alias list`
    Then STDOUT should be YAML containing:
      """
      @all: Run command against every registered alias.
      @hello:
        path: /path/to/wordpress
      @foo:
        path: {TEST_DIR}/foo
      """

  Scenario: Use environment variables in alias definitions
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @dev:
        user: ${env.TEST_WP_USER}
        path: ${env.TEST_WP_PATH}
      """

    When I run `TEST_WP_USER=admin TEST_WP_PATH=foo wp @dev eval "echo get_current_user_id();"`
    Then STDOUT should be:
      """
      1
      """

    When I run `TEST_WP_USER=admin TEST_WP_PATH=foo wp @dev option get home`
  Scenario: Use alternative aliases syntax without @ prefix
    Given a WP installation in 'foo'
    And I run `mkdir bar`
    And a wp-cli.yml file:
      """
      aliases:
        foo:
          path: foo
      """

    When I try `wp core is-installed`
    Then STDERR should contain:
      """
      Error: This does not seem to be a WordPress installation.
      """
    And the return code should be 1

    When I run `wp --alias=foo core is-installed`
    Then the return code should be 0

    When I run `wp --alias=foo core is-installed` from 'bar'
    Then the return code should be 0

  Scenario: Mix traditional and new alias syntax
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      aliases:
        bar:
          path: bar
      """

    When I run `wp @foo option get home`
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `wp --alias=bar option get home`
    Then STDOUT should be:
      """
      https://example.com
      """

  Scenario: Use numeric alias names
    Given an empty directory
    And a print-alias.php file:
      """
      <?php
      WP_CLI::log( WP_CLI::get_runner()->alias . ':' . basename( (string) WP_CLI::get_config( 'path' ) ) );
      """
    And a wp-cli.yml file:
      """
      @2025:
        path: site-2025
      @numbers:
        - 2025
      aliases:
        2026:
          path: site-2026
        0:
          path: site-0
      """

    When I run `wp cli alias list --format=json`
    Then STDOUT should match /^\{"@all":"[^"]+","@2025":\{"path":"[^"]+site-2025"\},"@numbers":\["@2025"\],"@2026":\{"path":"[^"]+site-2026"\},"@0":\{"path":"[^"]+site-0"\}\}$/

    When I run `wp @2025 --skip-wordpress eval-file print-alias.php`
    Then STDOUT should be:
      """
      2025:site-2025
      """

    When I run `wp @2026 --skip-wordpress eval-file print-alias.php`
    Then STDOUT should be:
      """
      2026:site-2026
      """

    When I run `wp @0 --skip-wordpress eval-file print-alias.php`
    Then STDOUT should be:
      """
      0:site-0
      """

    When I run `wp --skip-wordpress eval-file print-alias.php --alias=0`
    Then STDOUT should be:
      """
      0:site-0
      """

    When I run `wp @all --skip-wordpress eval-file print-alias.php`
    Then STDOUT should be:
      """
      @2025
      2025:site-2025
      @2026
      2026:site-2026
      @0
      0:site-0
      """

  Scenario: Reject an --alias flag without a name
    Given an empty directory
    And a wp-cli.yml file:
      """
      @1:
        path: foo
      """

    When I try `wp --alias cli version`
    Then STDERR should be:
      """
      Error: The --alias parameter cannot be empty when provided.
      """
    And STDOUT should be empty
    And the return code should be 1

    When I try `wp --alias= cli version`
    Then STDERR should be:
      """
      Error: The --alias parameter cannot be empty when provided.
      """
    And STDOUT should be empty
    And the return code should be 1

  Scenario: Use environment variables in SSH alias definitions
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @prod:
        ssh: ${env.SSH_USER}@${env.SSH_HOST}:${env.SSH_PATH}
      """

    When I run `SSH_USER=admin SSH_HOST=example.com SSH_PATH=/var/www wp cli alias get @prod`
    Then STDOUT should be:
      """
      ssh: admin@example.com:/var/www
      """

  Scenario: Handle missing environment variables gracefully
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @test:
        path: ${env.NONEXISTENT_VAR}/wordpress
      """

    When I run `wp cli alias get @test`
    Then STDOUT should contain:
      """
      ${env.NONEXISTENT_VAR}
      """

  Scenario: View aliases without environment variable interpolation using --raw flag
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      @dev:
        user: ${env.TEST_WP_USER}
        path: ${env.TEST_WP_PATH}
      @prod:
        ssh: ${env.SSH_USER}@${env.SSH_HOST}:${env.SSH_PATH}
      """

    When I run `TEST_WP_USER=admin TEST_WP_PATH=foo wp cli alias get @dev --raw`
    Then STDOUT should be:
      """
      user: ${env.TEST_WP_USER}
      path: ${env.TEST_WP_PATH}
      """

    When I run `SSH_USER=admin SSH_HOST=example.com SSH_PATH=/var/www wp cli alias get @prod --raw`
    Then STDOUT should be:
      """
      ssh: ${env.SSH_USER}@${env.SSH_HOST}:${env.SSH_PATH}
      """

    When I run `wp cli alias list --raw --format=json`
    Then STDOUT should contain:
      """
      ${env.TEST_WP_USER}
      """
    And STDOUT should contain:
      """
      ${env.SSH_USER}
      """

  Scenario: Use --alias flag with groups
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      aliases:
        foo:
          path: foo
        bar:
          path: bar
        both:
          - foo
          - bar
      """

    When I run `wp --alias=foo option update home "http://apple.com"`
    And I run `wp --alias=foo option get home`
    Then STDOUT should contain:
      """
      http://apple.com
      """

    When I run `wp --alias=bar option update home "http://google.com"`
    And I run `wp --alias=bar option get home`
    Then STDOUT should contain:
      """
      http://google.com
      """

    When I run `wp --alias=both option get home`
    Then STDOUT should be:
      """
      @foo
      http://apple.com
      @bar
      http://google.com
      """

  Scenario: List aliases defined with new syntax
    Given an empty directory
    And a wp-cli.yml file:
      """
      aliases:
        foo:
          path: foo
      """

    When I run `wp eval --skip-wordpress "echo \WP_CLI\Path::normalize( DIRECTORY_SEPARATOR === '/' ? realpath( getcwd() ) : getcwd() );"`
    Then save STDOUT as {TEST_DIR}

    When I run `wp cli alias list`
    Then STDOUT should be YAML containing:
      """
      @all: Run command against every registered alias.
      @foo:
        path: {TEST_DIR}/foo
      """

  Scenario: Error when invalid alias provided with --alias flag
    Given an empty directory

    When I try `wp --alias=test option get home`
    Then STDERR should be:
      """
      Error: Alias 'test' not found.
      """

  Scenario: Backwards compatibility with @all for new syntax
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      aliases:
        foo:
          path: foo
        bar:
          path: bar
      """

    When I run `wp --alias=foo option update home "http://apple.com"`
    And I run `wp --alias=foo option get home`
    Then STDOUT should contain:
      """
      http://apple.com
      """

    When I run `wp --alias=bar option update home "http://google.com"`
    And I run `wp --alias=bar option get home`
    Then STDOUT should contain:
      """
      http://google.com
      """

    When I run `wp --alias=all option get home`
    Then STDOUT should be:
      """
      @foo
      http://apple.com
      @bar
      http://google.com
      """

  Scenario: Mix @prefix and --alias flag with same config
    Given a WP installation in 'foo'
    And a wp-cli.yml file:
      """
      aliases:
        foo:
          path: foo
      """

    When I run `wp @foo option get home`
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `wp --alias=foo option get home`
    Then STDOUT should be:
      """
      https://example.com
      """

  Scenario: Run alias groups in parallel with WP_CLI_ALIAS_GROUPS_PARALLEL environment variable
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @both:
        - @foo
        - @bar
      @foo:
        path: foo
      @bar:
        path: bar
      env:
        WP_CLI_ALIAS_GROUPS_PARALLEL: 1
      """

    When I run `wp @foo option update home "http://parallel-foo.com"`
    And I run `wp @bar option update home "http://parallel-bar.com"`
    And I run `wp @both option get home`
    Then STDOUT should contain:
      """
      @foo
      """
    And STDOUT should contain:
      """
      http://parallel-foo.com
      """
    And STDOUT should contain:
      """
      @bar
      """
    And STDOUT should contain:
      """
      http://parallel-bar.com
      """

    When I run `wp @both option get home --quiet`
    Then STDOUT should contain:
      """
      http://parallel-foo.com
      """
    And STDOUT should contain:
      """
      http://parallel-bar.com
      """

  Scenario: Using --quiet with @all suppresses alias names but still outputs command results
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      """

    When I run `wp @all eval "echo 'output-from-alias' . PHP_EOL;"`
    Then STDOUT should be:
      """
      @foo
      output-from-alias
      @bar
      output-from-alias
      """

    When I run `wp @all eval "echo 'output-from-alias' . PHP_EOL;" --quiet`
    Then STDOUT should be:
      """
      output-from-alias
      output-from-alias
      """

  Scenario: Redirecting alias group output to files preserves output from all aliases
    Given an empty directory
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      """
    And a print-alias.php file:
      """
      <?php
      $alias = WP_CLI::get_runner()->alias;
      WP_CLI::log( 'out-' . $alias );
      WP_CLI::warning( 'err-' . $alias );
      """

    When I run `wp @all --skip-wordpress eval-file print-alias.php > out.txt 2> err.txt`
    Then the out.txt file should be:
      """
      @foo
      out-foo
      @bar
      out-bar
      """
    And the err.txt file should be:
      """
      Warning: err-foo
      Warning: err-bar
      """

  Scenario: STDIN piped to alias group is passed to each alias in the group
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      @both:
       - @foo
       - @bar
      """
    And a stdin.php file:
      """
      <?php echo get_option( 'home' ) . "\n";
      """

    When I run `wp @foo option update home "http://foo.example.com"`
    And I run `wp @bar option update home "http://bar.example.com"`
    And I run `cat stdin.php | wp @both eval-file -`
    Then STDOUT should contain:
      """
      http://foo.example.com
      """
    And STDOUT should contain:
      """
      http://bar.example.com
      """

  Scenario: STDIN piped to alias group in parallel mode is passed to each alias
    Given a WP installation in 'foo'
    And a WP installation in 'bar'
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      @both:
       - @foo
       - @bar
      env:
        WP_CLI_ALIAS_GROUPS_PARALLEL: 1
      """
    And a stdin.php file:
      """
      <?php echo get_option( 'home' ) . "\n";
      """

    When I run `wp @foo option update home "http://foo.example.com"`
    And I run `wp @bar option update home "http://bar.example.com"`
    And I run `wp @both eval-file - < stdin.php`
    Then STDOUT should contain:
      """
      http://foo.example.com
      """
    And STDOUT should contain:
      """
      http://bar.example.com
      """

  Scenario: Delete an alias stored in the modern aliases YAML format
    Given an empty directory
    And a wp-cli.yml file:
      """
      aliases:
        foo:
          ssh: foo@bar:/path/to/wordpress
        dev:
          ssh: user@hostname:/path/to/wordpress
      """

    When I run `wp cli alias delete @dev --config=project`
    Then STDOUT should be:
      """
      Success: Deleted 'dev' alias.
      """
    And the wp-cli.yml file should not contain:
      """
      dev:
      """

    When I run `wp cli alias list`
    Then STDOUT should be YAML containing:
      """
      @all: Run command against every registered alias.
      @foo:
        ssh: foo@bar:/path/to/wordpress
      """
    And STDOUT should not contain:
      """
      @dev:
      """

    When I try `wp cli alias delete @dev --config=project`
    Then STDERR should be:
      """
      Error: No alias found with key '@dev'.
      """

  Scenario: Adding, updating, and deleting aliases preserves subcommand config in wp-cli.yml
    Given an empty directory
    And a wp-cli.yml file:
      """
      core download:
        locale: de_DE
      post list:
        format: json
      """

    When I run `wp cli alias add @prod --set-ssh=user@host:/srv/wp --config=project`
    Then STDOUT should be:
      """
      Success: Added 'prod' alias.
      """
    And the wp-cli.yml file should contain:
      """
      core download:
        locale: de_DE
      post list:
        format: json
      aliases:
        prod:
          ssh: user@host:/srv/wp
      """

    When I run `wp cli alias list`
    Then STDOUT should not contain:
      """
      @core download:
      """
    And STDOUT should not contain:
      """
      @post list:
      """

    When I run `wp cli alias update @prod --set-user=admin --config=project`
    Then STDOUT should be:
      """
      Success: Updated 'prod' alias.
      """

    When I run `wp cli alias delete @prod --config=project`
    Then STDOUT should be:
      """
      Success: Deleted 'prod' alias.
      """
    And the wp-cli.yml file should contain:
      """
      core download:
        locale: de_DE
      post list:
        format: json
      """
    And the wp-cli.yml file should not contain:
      """
      aliases:
      """

  Scenario: Updating an alias defined in both legacy and modern formats uses the last valid definition
    Given an empty directory
    And a wp-cli.yml file:
      """
      @prod:
        ssh: legacy@host:/srv/legacy
      aliases:
        prod:
          ssh: modern@host:/srv/modern
      """

    When I run `wp cli alias update @prod --set-user=admin --config=project`
    Then STDOUT should be:
      """
      Success: Updated 'prod' alias.
      """
    And the wp-cli.yml file should contain:
      """
      aliases:
        prod:
          ssh: modern@host:/srv/modern
          user: admin
      """
    And the wp-cli.yml file should not contain:
      """
      legacy@host
      """

    Given a wp-cli.yml file:
      """
      aliases:
        prod:
          ssh: modern@host:/srv/modern
      @prod:
        ssh: legacy@host:/srv/legacy
      """

    When I run `wp cli alias update @prod --set-user=admin --config=project`
    Then STDOUT should be:
      """
      Success: Updated 'prod' alias.
      """
    And the wp-cli.yml file should contain:
      """
      aliases:
        prod:
          ssh: legacy@host:/srv/legacy
          user: admin
      """
    And the wp-cli.yml file should not contain:
      """
      modern@host
      """

    Given a wp-cli.yml file:
      """
      @prod:
        ssh: legacy@host:/srv/legacy
        path: /srv/wp
      aliases:
        prod: false
      """

    When I run `wp cli alias update @prod --set-user=admin --config=project`
    Then STDOUT should be:
      """
      Success: Updated 'prod' alias.
      """
    And the wp-cli.yml file should contain:
      """
      aliases:
        prod:
          ssh: legacy@host:/srv/legacy
          path: /srv/wp
          user: admin
      """

  Scenario: Alias groups ignore empty redirected STDIN
    Given an empty directory
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      @both:
        - @foo
        - @bar
      """
    And a check-stdin.php file:
      """
      <?php
      /**
       * Check whether STDIN is detected.
       *
       * @when before_wp_load
       */
      WP_CLI::add_command(
          'check-stdin',
          static function () {
              WP_CLI::line( WP_CLI\Utils\has_stdin() ? 'stdin=true' : 'stdin=false' );
          }
      );
      """
    And I run `php -r "file_put_contents( 'empty.txt', '' );"`

    When I run `wp @both --require=check-stdin.php check-stdin < empty.txt`
    Then STDOUT should be:
      """
      @foo
      stdin=false
      @bar
      stdin=false
      """

  Scenario: Alias groups preserve distinct global and local --context flags
    Given an empty directory
    And a wp-cli.yml file:
      """
      @foo:
        path: foo
      @bar:
        path: bar
      @both:
        - @foo
        - @bar
      """
    And a show-context.php file:
      """
      <?php
      /**
       * Inspect global and local --context flags.
       *
       * @when before_wp_load
       *
       * [--context=<context>]
       * : Local context argument.
       */
      WP_CLI::add_command(
          'show-context',
          static function ( $args, $assoc_args ) {
              $cli_args = array_values(
                  array_filter(
                      array_slice( (array) $GLOBALS['argv'], 1 ),
                      'is_string'
                  )
              );

              list( , , $global_assoc, $local_assoc ) = WP_CLI\Configurator::extract_assoc( $cli_args );

              $global_ctx = '';
              foreach ( $global_assoc as $pair ) {
                  if ( 'context' === $pair[0] && is_string( $pair[1] ) ) {
                      $global_ctx = $pair[1];
                  }
              }

              $local_ctx = '';
              foreach ( $local_assoc as $pair ) {
                  if ( 'context' === $pair[0] && is_string( $pair[1] ) ) {
                      $local_ctx = $pair[1];
                  }
              }

              $config_ctx = WP_CLI::get_config( 'context' );
              $assoc_ctx  = isset( $assoc_args['context'] ) ? (string) $assoc_args['context'] : '';

              WP_CLI::line( "global={$global_ctx} local={$local_ctx} config={$config_ctx} assoc={$assoc_ctx}" );
          }
      );
      """

    When I run `wp @both --require=show-context.php --context=admin show-context --context=edit`
    Then STDOUT should be:
      """
      @foo
      global=admin local=edit config=edit assoc=
      @bar
      global=admin local=edit config=edit assoc=
      """

    When I run `wp --context=admin --alias=both --require=show-context.php show-context --context=edit`
    Then STDOUT should be:
      """
      @foo
      global=admin local=edit config=edit assoc=
      @bar
      global=admin local=edit config=edit assoc=
      """

    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp @both --require=show-context.php --context=admin show-context --context=edit`
    Then STDOUT should be:
      """
      @foo
      global=admin local=edit config=admin assoc=edit
      @bar
      global=admin local=edit config=admin assoc=edit
      """
