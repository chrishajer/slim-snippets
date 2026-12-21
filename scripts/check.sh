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

# Fail if git can't list the files, so an empty loop can't pass for a clean lint.
files=$(git ls-files '*.php') && [[ -n "$files" ]] || { echo "FAILED: git ls-files '*.php'"; exit 1; }
while IFS= read -r f; do
	php -l "$f" >/dev/null || failed="$failed\n  php -l $f"
done <<< "$files"

if [[ -n "${SLIM_WP_PATH:-}" ]]; then
	# check.php prints ALL PASSED before its shutdown cleanup, so require exit 0 too.
	out=$(cd "$SLIM_WP_PATH" && wp eval-file "$repo/tests/check.php" --user="${SLIM_WP_USER:-admin}" 2>&1)
	rc=$?
	echo "$out" | tail -n 40
	[[ "$rc" -eq 0 ]] && echo "$out" | grep -qx 'ALL PASSED' || failed="$failed\n  tests/check.php (exit $rc)"
else
	echo "Skipped tests/check.php: SLIM_WP_PATH is not set."
fi

if [[ -n "$failed" ]]; then
	printf 'FAILED:%b\n' "$failed"
	exit 1
fi
echo "All checks passed."
