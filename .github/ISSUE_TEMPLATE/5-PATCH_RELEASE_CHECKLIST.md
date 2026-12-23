---
name: "\U0001F527 Patch Release Checklist"
about: "\U0001F512 Maintainers only: create a checklist for a patch release process"
title: 'Release checklist for v3.x.x'
labels: 'i: scope:distribution'
assignees: 'schlessera'

---
# Patch Release Checklist - v3.x.x

A patch release goes through the same workflows as a regular release (`Prepare Release`, `Release`, `Post-Release Automation`), so the regular release checklist describes each step in more detail. What sets a patch release apart is minimal-changeset discipline: only the targeted fix(es) enter the built Phar, with no full dependency update and no unrelated package bumps.

The workflows cut a patch release from `main` when `main` in both `wp-cli/wp-cli` and `wp-cli/wp-cli-bundle` carries nothing since the previous release besides the fix(es) and the post-release version bumps. If `main` has already moved on with unrelated changes, cut it from `release-3-x-x` branches instead: follow [Releasing from a release branch](#releasing-from-a-release-branch) in place of "Updating WP-CLI" below, then continue with "Tagging, Signing & Publishing".

### Preparation

- [ ] Mention on Slack that a release is being prepared

    People should wait with updating until the announcement. Before that, things are still in motion.

- [ ] Tag point release(s) for any bundled command package(s) containing fixes

    If a bug fix lives in a bundled command package (e.g. `wp-cli/package-command`), tag a patch release above the version bundled in the previous WP-CLI release.

- [ ] Verify all tests pass in the [automated test suite](https://github.com/wp-cli/automated-tests)

    If the fix touches `wp-cli/wp-cli` or a bundled command, make sure `wp-cli-nightly.phar` is rebuilt before running `automated-tests` so both source and Phar legs test the fixed code.

- [ ] Make sure a `3.x.x` milestone exists in `wp-cli/wp-cli-bundle` and `wp-cli/wp-cli` with the fix PRs assigned. The contributor list and changelog are built from it.

- [ ] Preview the contributor list and release notes (from within the [`wp-cli/wp-cli-dev`](https://github.com/wp-cli/wp-cli-dev/) project repo)

    ```
    wp maintenance contrib-list --release=3.x.x --format=markdown
    wp maintenance release-notes --release=3.x.x
    ```

    When cutting from a release branch before the tag exists, also pass `--bundle-ref=release-3-x-x` so the commands read that branch's `composer.lock` instead of `main`.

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

    A patch release from `main` requires all three digits (`^3.x.x`); `Prepare Release` rejects `^3.x` and anything that does not lock exactly this version. Check that `composer.lock` references the version bump commit that was just merged into `wp-cli/wp-cli` `main`.

- [ ] Push the `release-3-x-x` branch, open the PR and merge it once CI and `Deployment` have succeeded.

### Tagging, Signing & Publishing

- [ ] Optional: dry-run the [`Prepare Release`](https://github.com/wp-cli/wp-cli/actions/workflows/prepare-release.yml) workflow with the patch version and **Dry run** ticked.

- [ ] Run the [`Prepare Release`](https://github.com/wp-cli/wp-cli/actions/workflows/prepare-release.yml) workflow with the patch version (e.g. `3.1.1`).

    On top of the regular checks, it refuses a patch version whose predecessor (`v3.1.0` for `3.1.1`) was never released. It tags both repositories and dispatches the `Release` workflow, which creates the two draft releases with the changelog, Phar, manifest and checksums.

- [ ] Sign the Phar with GPG and attach the signatures to **both** draft releases, exactly as in the regular release checklist.

- [ ] Review and publish the draft releases on [`wp-cli/wp-cli-bundle`](https://github.com/wp-cli/wp-cli-bundle/releases) first, then [`wp-cli/wp-cli`](https://github.com/wp-cli/wp-cli/releases).

    Publishing on `wp-cli/wp-cli` triggers [`Post-Release Automation`](https://github.com/wp-cli/wp-cli/actions/workflows/post-release.yml), which re-runs itself from `main`. It verifies the published assets and signatures (including `wp-cli/wp-cli-bundle` when already published), promotes the release to stable in [`wp-cli/builds`](https://github.com/wp-cli/builds) (including `deb/php-wpcli_latest_all.deb`), triggers handbook regeneration in [`wp-cli/handbook`](https://github.com/wp-cli/handbook) once stable is promoted, opens the PRs that bump `VERSION` back to the next alpha (e.g. `3.2.0-alpha` after `3.1.1`) and reset the bundle to `"dev-main"`, and closes the shipped milestones (including `wp-cli/handbook`, if open).

    A patch for an older release line (e.g. `3.0.2` after `3.1.0` is out) is verified the same way, but is not marked as the latest release and does not touch stable or trigger handbook regeneration.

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

- [ ] Review and merge the automated "Update handbook" PR in [`wp-cli/handbook`](https://github.com/wp-cli/handbook/pulls), if one was opened (skipped for patches of an older release line, or when no docs changed).

- [ ] Update `contributions/roadmap.md` in `wp-cli/handbook` to mention the current stable version.

- [ ] Publish the blog post on make.wordpress.org/cli.

- [ ] Announce release on the [WP-CLI X/Twitter account](https://x.com/wpcli). Optional: announce in the [`#cli`](https://wordpress.slack.com/messages/C02RP4T41) Slack room.

### Releasing from a release branch

Use this in place of "Updating WP-CLI" when `main` already carries unrelated changes. The branches have to be named `release-3-x-x` (e.g. `release-3-1-2`) in **both** repositories, as `Prepare Release` derives the name from the version.

#### In [`wp-cli/wp-cli`](https://github.com/wp-cli/wp-cli/)

- [ ] Branch `release-3-x-x` off the previous release tag and cherry-pick only the fix commits:

    ```
    git checkout -b release-3-x-x v3.x.(x-1)
    git cherry-pick <fix commits>
    ```

- [ ] Set `VERSION` to `3.x.x` and update the version mention and release notes link in `README.md`.

- [ ] Point the branch alias in `composer.json` at the patch line, so the bundle can require `~3.x.x` before the tag exists (the `dev-main` alias does not apply to this branch):

    ```json
    "extra": {
        "branch-alias": {
            "dev-release-3-x-x": "3.x.x-dev"
        }
    }
    ```

    With `release-3-1-2` that is `"dev-release-3-1-2": "3.1.x-dev"`.

- [ ] Commit and push the branch. Do not tag anything by hand.

#### In [`wp-cli/wp-cli-bundle`](https://github.com/wp-cli/wp-cli-bundle/)

- [ ] Branch `release-3-x-x` off the previous release tag, lock the framework to the release branch commit and update only the patched package(s):

    ```
    git checkout -b release-3-x-x v3.x.(x-1)
    composer require wp-cli/wp-cli:~3.x.x --no-update
    composer update wp-cli/wp-cli wp-cli/<fixed>-command
    ```

    Use `~3.x.x`, not `^3.x.x`: `main`'s `3.x-dev` alias also satisfies `^3.x.x`, and Composer would lock `main`. `Prepare Release` only accepts `~3.x.x` for a release branch.

    Check that `composer.lock` locks `wp-cli/wp-cli` at the tip of its `release-3-x-x` branch (`source.reference`, the commit carrying `VERSION` `3.x.x`). That commit is what gets tagged.

- [ ] Push the branch and wait for `Deployment` to build `wp-cli-release.*`, RPM and DEB. There is no PR to merge: the branch itself is what gets tagged.

#### Then

- [ ] Continue with [Tagging, Signing & Publishing](#tagging-signing--publishing), ticking **Patch releases only: release from the release-X-Y-Z branches instead of main** when running `Prepare Release`.

    Both tags have to descend from the previous release's tags. The `Prepare Release` run summary lists every commit since the previous release in both repositories; the reviewer of the `release` environment approves exactly that list, so check it before approving the `tag` job.

    `Post-Release Automation` behaves as described above, except that it opens no version bump PR, since `main` is not on `3.x.x`. A tag cut from a release that predates the automation (e.g. off `v3.0.1`) does not carry `post-release.yml`, so publishing starts nothing: run [`Post-Release Automation`](https://github.com/wp-cli/wp-cli/actions/workflows/post-release.yml) by hand from `main` with the tag.

- [ ] Once the release is out, delete the `release-3-x-x` branches in both repositories. A leftover branch with the same `3.x.x-dev` alias can make Composer lock the wrong branch for the next patch.

    The tag on a release branch is not part of `main`. Later patches of the same line therefore have to be cut from a release branch as well (branched off this tag), unless the tag is merged into `main` first. `Prepare Release` refuses a patch whose predecessor tag it does not descend from.
