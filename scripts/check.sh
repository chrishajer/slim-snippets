#!/bin/bash
# Checks that must pass before a PR; CI runs the same script.
#   bash scripts/check.sh                       lint every PHP file
#   SLIM_WP_PATH=/path/to/wp bash scripts/check.sh
#                                               also run tests/check.php on that site,
#                                               which must have this plugin active
# SLIM_WP_USER picks the admin user for the self-check (default: admin).
cd "$(dirname "$0")/.." || exit 1
repo=$(pwd)
failed=""

for f in $(git ls-files '*.php'); do
	php -l "$f" >/dev/null || failed="$failed\n  php -l $f"
done

if [ -n "${SLIM_WP_PATH:-}" ]; then
	out=$(cd "$SLIM_WP_PATH" && wp eval-file "$repo/tests/check.php" --user="${SLIM_WP_USER:-admin}" 2>&1)
	echo "$out" | tail -n 40
	echo "$out" | grep -qx 'ALL PASSED' || failed="$failed\n  tests/check.php"
else
	echo "Skipped tests/check.php: SLIM_WP_PATH is not set."
fi

if [ -n "$failed" ]; then
	printf "FAILED:$failed\n"
	exit 1
fi
echo "All checks passed."
