#!/bin/sh
set -eu

# Run --preflight in a clean checkout with lockfile-installed dependencies.
# The full suite runs in the app container with a dedicated PostgreSQL database.
case "$#:${1-}" in
    0:|1:--preflight) ;;
    *) printf 'Usage: %s [--preflight]\n' "$0" >&2; exit 2 ;;
esac

composer validate --strict
php scripts/community-boundary.php
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=512M --no-progress
# A fresh checkout has no ignored Wayfinder modules yet.
php artisan wayfinder:generate --with-form
npm run check
npm run types:check
npm run test:ui
npm run build
if [ "${1-}" = --preflight ]; then
    exit 0
fi

if [ "${AIBLUE_SANDBOX_PICOMATCH_EXCEPTION:-}" = 1 ]; then
    node scripts/audit-frontend.mjs --sandbox-picomatch-exception
else
    npm audit
fi

# The full migration-heavy suite retains framework state across test classes.
# Artisan test launches a separate PHPUnit process and drops PHP's -d setting;
# invoke PHPUnit directly so this CLI-only limit applies to the actual suite.
php -d memory_limit=384M vendor/bin/phpunit --configuration=phpunit.xml \
  --filter test_legacy_transition_preserves_exact_historical_run_and_unknown_hold_and_grants_no_future_project \
  --fail-on-empty-test-suite
php -d memory_limit=384M vendor/bin/phpunit --configuration=phpunit.xml
composer audit
php scripts/inventory.php
php scripts/release-inventory.php
