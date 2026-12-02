---
name: "\U0001F527 Patch Release Checklist"
about: "\U0001F512 Maintainers only: create a checklist for a patch release process"
title: 'Release checklist for v3.x.x'
labels: 'i: scope:distribution'
assignees: 'schlessera'

---
# Patch Release Checklist - v3.x.x

The release automation (`Prepare Release`, `Release`, `Post-Release Automation`) only handles `X.Y.0` releases cut from `main`. Patch releases are cut from a release branch and follow the manual process below; the workflows reject non-zero patch versions, and `Post-Release Automation` skips a published `vX.Y.Z` release with a notice.

Apply minimal-changeset discipline so only the targeted fix(es) enter the built Phar (no full dependency updates or unrelated package bumps).

### Preparation

- [ ] Mention on Slack that a release is being prepared

    People should wait with updating until the announcement. Before that, things are still in motion.

- [ ] Tag point release(s) for any bundled command package(s) containing fixes

    If a bug fix lives in a bundled command package (e.g. `wp-cli/package-command`), tag a patch release above the version bundled in the previous WP-CLI release and update only that package (plus `wp-cli/wp-cli`) in `wp-cli/wp-cli-bundle`'s `composer.lock` — avoid a full `composer update`.

- [ ] Verify all tests pass in the [automated test suite](https://github.com/wp-cli/automated-tests)

    If the fix touches `wp-cli/wp-cli` or a bundled command, make sure `wp-cli-nightly.phar` is rebuilt before running `automated-tests` so both source and Phar legs test the fixed code.

- [ ] Regenerate command and internal API docs *(only if command docs changed)*

    ```
    git clone git@github.com:wp-cli/handbook.git
    cd handbook
    WP_CLI_PACKAGES_DIR=bin/packages ../wp-cli-bundle/vendor/bin/wp handbook gen-all
    ```

- [ ] Fetch the list of contributors (from within the [`wp-cli/wp-cli-dev`](https://github.com/wp-cli/wp-cli-dev/) project repo)

    ```
    GITHUB_TOKEN=<token> wp maintenance contrib-list --format=markdown
    ```

- [ ] Generate release notes for updated packages (from within the [`wp-cli/wp-cli-dev`](https://github.com/wp-cli/wp-cli-dev/) project repo)

    ```
    GITHUB_TOKEN=<token> wp maintenance release-notes
    ```

- [ ] Draft release post on the [make.wordpress.org CLI blog](https://make.wordpress.org/cli/wp-admin/post-new.php)

    Note down the permalink already now, as it will be needed in later steps.

### Updating WP-CLI

#### In [`wp-cli/wp-cli`](https://github.com/wp-cli/wp-cli/)

- [ ] Prepare the patch release branch with only the targeted fix(es):
    - If `main` has **only** the targeted hotfix commit(s) since the previous release, branch `prepare-3-x-x` directly off `main`.
    - If `main` has already diverged with unrelated changes, branch off the last tagged release and cherry-pick only the bug-fix commits:

      ```
      git checkout v3.x.0
      git checkout -b release-3-x-1
      ```

- [ ] Update the WP-CLI version mention and release notes link in `wp-cli/wp-cli`'s `README.md` ([ref](https://github.com/wp-cli/wp-cli/issues/3647)).

- [ ] Verify `php-cli-tools` version is locked (not `dev-main`) in `composer.json`.

- [ ] Ensure that the contents of [VERSION](https://github.com/wp-cli/wp-cli/blob/main/VERSION) in `wp-cli/wp-cli` are set to the patch version (`3.x.x`).

- [ ] Submit the PR and merge it once all checks are green.

- [ ] Create and push the Git tag for the new version (`v3.x.x`). **Do not create a GitHub _release_ just yet**.

#### In [`wp-cli/wp-cli-bundle`](https://github.com/wp-cli/wp-cli-bundle/)

- [ ] Create a branch called `release-3-x-x` (**branch name is very important here!** Pushing `release-**` triggers the `wp-cli-release.*`, RPM, and DEB builds in `Deployment`).

    If `main` has diverged with unrelated dependency bumps since the last release, branch `release-3-x-x` from the previous release tag and update only `wp-cli/wp-cli` and the specific patched command package(s) in `composer.lock`.

- [ ] Lock the framework version in `composer.json` (and update only the targeted package(s) in `composer.lock`):

    ```
    composer require wp-cli/wp-cli:^3.x.x --no-install
    ```

### Updating the Phar build

- [ ] Create a PR from the `release-3-x-x` branch in `wp-cli/wp-cli-bundle`, wait for CI and `Deployment` (`wp-cli-release.*`, RPM, DEB) to succeed, and merge it.

- [ ] Create and push a Git tag (`v3.x.x`) on `wp-cli/wp-cli-bundle`. **Do not create a GitHub _release_ just yet**.

- [ ] Create a stable [Phar build](https://github.com/wp-cli/builds/tree/gh-pages/phar):

    ```
    cd wp-cli/builds/phar
    cp wp-cli-release.phar wp-cli.phar
    cp wp-cli-release.manifest.json wp-cli.manifest.json
    md5 -q wp-cli.phar > wp-cli.phar.md5 # On Linux: md5sum wp-cli.phar | cut -d ' ' -f 1 > wp-cli.phar.md5
    shasum -a 256 wp-cli.phar | cut -d ' ' -f 1 > wp-cli.phar.sha256
    shasum -a 512 wp-cli.phar | cut -d ' ' -f 1 > wp-cli.phar.sha512
    ```

- [ ] Sign the release with GPG (see <https://github.com/wp-cli/wp-cli/issues/2121>):

    ```
    gpg --output wp-cli.phar.gpg --default-key releases@wp-cli.org --sign wp-cli.phar
    gpg --output wp-cli.phar.asc --default-key releases@wp-cli.org --detach-sig --armor wp-cli.phar
    ```

    Note: The GPG key for `releases@wp-cli.org` has to be shared amongst maintainers.

- [ ] Verify the signature with `gpg --verify wp-cli.phar.asc wp-cli.phar`

- [ ] Perform one last sanity check on the Phar by ensuring it displays its information:

    ```
    php wp-cli.phar --info
    ```

- [ ] Commit the Phar, hashes, and signatures to the `builds` repo (only the unversioned `wp-cli.phar*` / `wp-cli.manifest.json` files):

    ```
    cd ..
    git status
    git add phar
    git commit -m "Update stable to v3.x.x"
    git push
    ```

- [ ] Create actual releases on GitHub: upload the signed Phar and checksums from the `builds` repo.

    ```
    RELEASE_DIR=$(mktemp -d)
    cp phar/wp-cli.phar "$RELEASE_DIR/wp-cli-3.x.x.phar"
    cp phar/wp-cli.phar.gpg "$RELEASE_DIR/wp-cli-3.x.x.phar.gpg"
    cp phar/wp-cli.phar.asc "$RELEASE_DIR/wp-cli-3.x.x.phar.asc"
    cp phar/wp-cli.phar.md5 "$RELEASE_DIR/wp-cli-3.x.x.phar.md5"
    cp phar/wp-cli.phar.sha256 "$RELEASE_DIR/wp-cli-3.x.x.phar.sha256"
    cp phar/wp-cli.phar.sha512 "$RELEASE_DIR/wp-cli-3.x.x.phar.sha512"
    cp phar/wp-cli.manifest.json "$RELEASE_DIR/wp-cli-3.x.x.phar.manifest.json"
    ```

    **Note:** Keep the `.phar.manifest.json` suffix (not `.manifest.json`) so `wp-cli-3.x.x.phar` sorts alphabetically first in GitHub Release assets; WP-CLI 2.x uses `assets[0]` as the PHAR download URL.

    Do this for both [`wp-cli/wp-cli`](https://github.com/wp-cli/wp-cli/) and [`wp-cli/wp-cli-bundle`](https://github.com/wp-cli/wp-cli-bundle/).

- [ ] Verify Phar release artifact:

    ```
    $ wp cli update
    $ wp cli version
    $ wp eval 'echo \WP_CLI\Utils\http_request( "GET", "https://api.wordpress.org/core/version-check/1.6/" )->body;' --skip-wordpress
    ```

### Verify the Debian and RPM builds

- [ ] In the [`wp-cli/builds`](https://github.com/wp-cli/builds) repository, verify that the Debian and RPM builds exist (generated automatically by the `release-3-x-x` `Deployment` workflow).

- [ ] Change symlink of `deb/php-wpcli_latest_all.deb` to point to the new stable version:

    ```
    cd deb
    ln -sf php-wpcli_3.x.x_all.deb php-wpcli_latest_all.deb
    cd ..
    git add deb/php-wpcli_latest_all.deb
    git commit -m "Update Debian latest symlink to v3.x.x"
    git push
    ```

### Verifying the Homebrew formulae

- [ ] Verify the Homebrew formulae were bumped.

    This happens on its own. Homebrew autobumps every `homebrew-core` formula that has not opted out via `no_autobump!` or a `livecheck ... skip`, and neither [`wp-cli`](https://github.com/Homebrew/homebrew-core/blob/master/Formula/w/wp-cli.rb) nor [`wp-cli-completion`](https://github.com/Homebrew/homebrew-core/blob/master/Formula/w/wp-cli-completion.rb) does. BrewTestBot polls every 3 hours, so expect the bump PRs to show up **a few hours after the release is published** — there is nothing to do but confirm they landed.

    If nothing has appeared by the next day, check [BrewTestBot's pull requests](https://github.com/Homebrew/homebrew-core/pulls?q=is%3Apr+author%3Aapp%2Fbrewtestbot+wp-cli) and only then open one by hand:

    ```
    brew bump-formula-pr --strict wp-cli --url=https://github.com/wp-cli/wp-cli/releases/download/v3.x.x/wp-cli-3.x.x.phar --sha256=$(wget -qO- https://github.com/wp-cli/wp-cli/releases/download/v3.x.x/wp-cli-3.x.x.phar | sha256sum | cut -d " " -f 1)
    ```

    Note that `wp-cli-completion` tracks the Git tag tarball rather than the Phar, so it needs its own bump with a different `--url`.

### Updating the website

- [ ] Verify <https://github.com/wp-cli/wp-cli.github.com#readme> is up-to-date.

- [ ] Update all version references and release notes URLs on the homepage (and localized homepages) in `wp-cli/wp-cli.github.com`.

- [ ] Update `contributions/roadmap.md` in `wp-cli/handbook` to mention the current stable version.

- [ ] Tag a release of `wp-cli/wp-cli.github.com`.

### Announcing

- [ ] Publish the blog post on make.wordpress.org/cli.

- [ ] Announce release on the [WP-CLI X/Twitter account](https://x.com/wpcli).

- [ ] Optional: Announce in the [`#cli`](https://wordpress.slack.com/messages/C02RP4T41) Slack room.

### Bumping WP-CLI version again *(when released from `main`)*

- [ ] Bump [VERSION](https://github.com/wp-cli/wp-cli/blob/main/VERSION) in [`wp-cli/wp-cli`](https://github.com/wp-cli/wp-cli) back to the next alpha version (e.g. `3.1.0-alpha`) so `wp cli update --nightly` works as expected.

- [ ] Change the version constraint on `"wp-cli/wp-cli"` in `wp-cli/wp-cli-bundle`'s [`composer.json`](https://github.com/wp-cli/wp-cli-bundle/blob/main/composer.json) file back to `"dev-main"`:

    ```
    composer require wp-cli/wp-cli:dev-main
    ```
