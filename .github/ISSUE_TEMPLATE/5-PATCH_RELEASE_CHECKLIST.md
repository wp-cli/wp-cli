---
name: "\U0001F527 Patch Release Checklist"
about: "\U0001F512 Maintainers only: create a checklist for a patch release process"
title: 'Release checklist for v3.x.x'
labels: 'i: scope:distribution'
assignees: 'schlessera'

---
# Patch Release Checklist - v3.x.x

A patch release goes through the same workflows as a regular release (`Prepare Release`, `Release`, `Post-Release Automation`), so the regular release checklist describes each step in more detail. What sets a patch release apart is minimal-changeset discipline: only the targeted fix(es) enter the built Phar, with no full dependency update and no unrelated package bumps.

The workflows cut patch releases from `main`, like regular releases. That works as long as `main` in both `wp-cli/wp-cli` and `wp-cli/wp-cli-bundle` carries nothing since the previous release besides the fix(es) and the post-release version bumps. If `main` has already moved on with unrelated changes, skip to [Fallback: releasing from a release branch](#fallback-releasing-from-a-release-branch).

### Preparation

- [ ] Mention on Slack that a release is being prepared

    People should wait with updating until the announcement. Before that, things are still in motion.

- [ ] Tag point release(s) for any bundled command package(s) containing fixes

    If a bug fix lives in a bundled command package (e.g. `wp-cli/package-command`), tag a patch release above the version bundled in the previous WP-CLI release.

- [ ] Verify all tests pass in the [automated test suite](https://github.com/wp-cli/automated-tests)

    If the fix touches `wp-cli/wp-cli` or a bundled command, make sure `wp-cli-nightly.phar` is rebuilt before running `automated-tests` so both source and Phar legs test the fixed code.

- [ ] Regenerate command and internal API docs *(only if command docs changed)*

    ```
    git clone git@github.com:wp-cli/handbook.git
    cd handbook
    WP_CLI_PACKAGES_DIR=bin/packages ../wp-cli-bundle/vendor/bin/wp handbook gen-all
    ```

- [ ] Make sure a `3.x.x` milestone exists in `wp-cli/wp-cli-bundle` and `wp-cli/wp-cli` with the fix PRs assigned. The contributor list and changelog are built from it.

- [ ] Preview the contributor list and release notes (from within the [`wp-cli/wp-cli-dev`](https://github.com/wp-cli/wp-cli-dev/) project repo)

    ```
    wp maintenance contrib-list --release=3.x.x --format=markdown
    wp maintenance release-notes --release=3.x.x
    ```

- [ ] Draft release post on the [make.wordpress.org CLI blog](https://make.wordpress.org/cli/wp-admin/post-new.php)

    Note down the permalink already now, as it will be needed in later steps.

### Updating WP-CLI

#### In [`wp-cli/wp-cli`](https://github.com/wp-cli/wp-cli/)

- [ ] Create a branch called `prepare-3-x-x` off `main`.

- [ ] Update the WP-CLI version mention and release notes link in `wp-cli/wp-cli`'s `README.md` ([ref](https://github.com/wp-cli/wp-cli/issues/3647)).

- [ ] Verify `php-cli-tools` version is locked (not `dev-main`) in `composer.json`.

- [ ] Set [VERSION](https://github.com/wp-cli/wp-cli/blob/main/VERSION) to the patch version (`3.x.x`).

- [ ] Submit the PR and merge it once all checks are green. Do not tag anything by hand.

#### In [`wp-cli/wp-cli-bundle`](https://github.com/wp-cli/wp-cli-bundle/)

- [ ] Create a branch called `release-3-x-x` (**branch name is very important here!** Pushing `release-**` triggers the `wp-cli-release.*`, RPM, and DEB builds in `Deployment`).

- [ ] Lock the framework to the patch version and update only the targeted package(s) in `composer.lock` — avoid a full `composer update`:

    ```
    composer require wp-cli/wp-cli:^3.x.x --no-update
    composer update wp-cli/wp-cli wp-cli/<fixed>-command
    ```

    A patch release requires `^3.x.x` (all three digits); `Prepare Release` rejects anything else. Check that `composer.lock` references the version bump commit that was just merged into `wp-cli/wp-cli` `main`.

- [ ] Push the `release-3-x-x` branch, open the PR and merge it once CI and `Deployment` have succeeded.

### Tagging, Signing & Publishing

- [ ] Optional: dry-run the [`Prepare Release`](https://github.com/wp-cli/wp-cli/actions/workflows/prepare-release.yml) workflow with the patch version and **Dry run** ticked.

- [ ] Run the [`Prepare Release`](https://github.com/wp-cli/wp-cli/actions/workflows/prepare-release.yml) workflow with the patch version (e.g. `3.1.1`).

    On top of the regular checks, it refuses a patch version whose predecessor (`v3.1.0` for `3.1.1`) was never released. It tags both repositories and dispatches the `Release` workflow, which creates the two draft releases with the changelog, Phar, manifest and checksums.

- [ ] Sign the Phar with GPG and attach the signatures to **both** draft releases, exactly as in the regular release checklist.

- [ ] Review and publish the draft releases on [`wp-cli/wp-cli`](https://github.com/wp-cli/wp-cli/releases) and [`wp-cli/wp-cli-bundle`](https://github.com/wp-cli/wp-cli-bundle/releases).

    Publishing triggers [`Post-Release Automation`](https://github.com/wp-cli/wp-cli/actions/workflows/post-release.yml). It verifies the published assets and signatures, promotes the release to stable in [`wp-cli/builds`](https://github.com/wp-cli/builds) (including `deb/php-wpcli_latest_all.deb`), opens the PRs that bump `VERSION` back to the next alpha (e.g. `3.2.0-alpha` after `3.1.1`) and reset the bundle to `"dev-main"`, and closes the shipped milestones.

    A patch for an older release line (e.g. `3.0.2` after `3.1.0` is out) is verified the same way, but is not marked as the latest release and does not touch stable.

- [ ] Approve and merge the two post-release PRs once their checks are green.

- [ ] Spot-check the upgrade path with `wp cli update`, `wp cli version` and:

    ```
    wp eval 'echo \WP_CLI\Utils\http_request( "GET", "https://api.wordpress.org/core/version-check/1.6/" )->body;' --skip-wordpress
    ```

### Post-Release Manual Tasks

- [ ] Verify the Homebrew formulae were bumped.

    This happens on its own: BrewTestBot polls every 3 hours, so expect the bump PRs for [`wp-cli`](https://github.com/Homebrew/homebrew-core/blob/master/Formula/w/wp-cli.rb) and [`wp-cli-completion`](https://github.com/Homebrew/homebrew-core/blob/master/Formula/w/wp-cli-completion.rb) **a few hours after the release is published**. If nothing has appeared by the next day, check [BrewTestBot's pull requests](https://github.com/Homebrew/homebrew-core/pulls?q=is%3Apr+author%3Aapp%2Fbrewtestbot+wp-cli) and only then open one by hand:

    ```
    brew bump-formula-pr --strict wp-cli --url=https://github.com/wp-cli/wp-cli/releases/download/v3.x.x/wp-cli-3.x.x.phar --sha256=$(wget -qO- https://github.com/wp-cli/wp-cli/releases/download/v3.x.x/wp-cli-3.x.x.phar | sha256sum | cut -d " " -f 1)
    ```

    Note that `wp-cli-completion` tracks the Git tag tarball rather than the Phar, so it needs its own bump with a different `--url`.

- [ ] Update all version references and release notes URLs on the homepage (and localized homepages) in `wp-cli/wp-cli.github.com`, and tag a release of it.

- [ ] Update `contributions/roadmap.md` in `wp-cli/handbook` to mention the current stable version.

- [ ] Publish the blog post on make.wordpress.org/cli.

- [ ] Announce release on the [WP-CLI X/Twitter account](https://x.com/wpcli). Optional: announce in the [`#cli`](https://wordpress.slack.com/messages/C02RP4T41) Slack room.

### Fallback: releasing from a release branch

The workflows only tag commits on `main`. When `main` already carries unrelated changes, cut the release by hand instead:

- [ ] In `wp-cli/wp-cli`, branch `release-3-x-x` off the previous release tag, cherry-pick only the fix commits, set `VERSION` to `3.x.x`, and tag `v3.x.x` on that branch.

- [ ] In `wp-cli/wp-cli-bundle`, branch `release-3-x-x` off the previous release tag, update only `wp-cli/wp-cli` and the patched package(s) in `composer.lock`, push it so `Deployment` builds `wp-cli-release.*`, RPM and DEB, and tag `v3.x.x` on it.

- [ ] Build the release assets from [`wp-cli/builds`](https://github.com/wp-cli/builds/tree/gh-pages/phar), sign them and verify the signature:

    ```
    cd wp-cli/builds/phar
    RELEASE_DIR=$(mktemp -d)
    cp wp-cli-release.phar "$RELEASE_DIR/wp-cli-3.x.x.phar"
    cp wp-cli-release.manifest.json "$RELEASE_DIR/wp-cli-3.x.x.phar.manifest.json"
    cd "$RELEASE_DIR"
    php wp-cli-3.x.x.phar --info
    md5sum wp-cli-3.x.x.phar | cut -d ' ' -f 1 > wp-cli-3.x.x.phar.md5
    shasum -a 256 wp-cli-3.x.x.phar | cut -d ' ' -f 1 > wp-cli-3.x.x.phar.sha256
    shasum -a 512 wp-cli-3.x.x.phar | cut -d ' ' -f 1 > wp-cli-3.x.x.phar.sha512
    gpg --output wp-cli-3.x.x.phar.gpg --default-key releases@wp-cli.org --sign wp-cli-3.x.x.phar
    gpg --output wp-cli-3.x.x.phar.asc --default-key releases@wp-cli.org --detach-sig --armor wp-cli-3.x.x.phar
    gpg --verify wp-cli-3.x.x.phar.asc wp-cli-3.x.x.phar
    ```

    **Note:** Keep the `.phar.manifest.json` suffix (not `.manifest.json`) so `wp-cli-3.x.x.phar` sorts alphabetically first in GitHub Release assets; WP-CLI 2.x uses `assets[0]` as the PHAR download URL.

- [ ] Create releases with all 7 assets on both [`wp-cli/wp-cli`](https://github.com/wp-cli/wp-cli/releases) and [`wp-cli/wp-cli-bundle`](https://github.com/wp-cli/wp-cli-bundle/releases), with the generated contributor list and release notes. Untick "Set as the latest release" if a newer release line is already out.

    Publishing still triggers `Post-Release Automation`, which verifies the assets, promotes stable if this is the newest release, and closes the milestones. It does not open a version bump PR, because `main` is not on `3.x.x`.

- [ ] Continue with [Post-Release Manual Tasks](#post-release-manual-tasks).
