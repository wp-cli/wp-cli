# Instructions

This package is part of WP-CLI. Cover fixes and features that change behavior with a Behat scenario in `features/`. Changes that do not affect behavior (e.g. documentation) need no tests, so use the `no tests needed` label if CI asks for one. A PHPUnit test in `tests/` is optional: add one only where it adds value beyond the Behat coverage (e.g. isolated logic with many edge cases). Behat coverage alone is sufficient, so do not write unit tests for changes it already covers.

Run only the narrowest checks: `composer phpcs -- <file>`, `composer phpstan`, `composer phpunit -- --filter <Test>`, `composer behat -- features/<name>.feature[:<line>]`. Do not run the full `composer test` for a small change: it installs WordPress once per scenario and needs a database.
