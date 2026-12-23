# Instructions

This package is part of WP-CLI. Cover fixes and features that change user-facing CLI behavior with a Behat scenario in `features/` when that directory exists (prefer extending an existing scenario). For repos without `features/` or for isolated internal logic, use a PHPUnit test in `tests/` instead. Either suite alone is sufficient; do not duplicate coverage. Docs, refactors, and PHPCS/PHPStan fixes need no new tests; use the `no tests needed` label if CI asks, and do not request tests when it is set.

Run only the narrowest checks: `composer phpcs -- <file>`, `composer phpstan`, `composer phpunit -- --filter <Test>`, `composer behat -- features/<name>.feature[:<line>]`. Do not run the full `composer test` for a small change: it installs WordPress once per scenario and needs a database.
