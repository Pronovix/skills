#!/usr/bin/env bash
set -euo pipefail

MODULE="${1:?Usage: $0 <module> <version>}"
VERSION="${2:?Usage: $0 <module> <version>}"
WORKSPACE="$PWD/.drupal-review-workspaces/$MODULE-$VERSION"
cd "$WORKSPACE"

composer require --dev mxr576/ddqg-composer-audit -W --no-interaction --no-progress -q
composer audit --format=table || true

vendor/bin/phpcs --standard=Drupal,DrupalPractice --report=summary "web/modules/custom/$MODULE" || true
vendor/bin/phpcs --standard=Drupal,DrupalPractice --report=emacs "web/modules/custom/$MODULE" >phpcs-details.txt 2>&1 || true
if [ -s phpcs-details.txt ]; then
  TOTAL_PHPCS=$(wc -l <phpcs-details.txt)
  echo "--- phpcs error details preview (first 30 of $TOTAL_PHPCS lines; full report in phpcs-details.txt) ---"
  head -n 30 phpcs-details.txt || true
fi

vendor/bin/phpstan analyze -l 5 --no-progress --error-format=raw "web/modules/custom/$MODULE" >phpstan-details.txt 2>&1 || true
if [ -s phpstan-details.txt ]; then
  TOTAL_PHPSTAN=$(wc -l <phpstan-details.txt)
  echo "--- phpstan details preview (first 50 of $TOTAL_PHPSTAN lines; full report in phpstan-details.txt) ---"
  head -n 50 phpstan-details.txt || true
else
  echo "[OK] No errors found by phpstan"
fi

INFO_FILES=()
while IFS= read -r f; do
  INFO_FILES+=("$f")
done < <(find "web/modules/custom/$MODULE" -name '*.info.yml')
head -n 100 "web/modules/custom/$MODULE/composer.json" "web/modules/custom/$MODULE/package.json" ${INFO_FILES[@]+"${INFO_FILES[@]}"} 2>/dev/null || true
echo "Files: $(find "web/modules/custom/$MODULE" -type f | wc -l) | LOC: $(find "web/modules/custom/$MODULE" -type f \( -name '*.php' -o -name '*.module' -o -name '*.inc' -o -name '*.install' -o -name '*.theme' -o -name '*.js' \) -exec cat {} + | wc -l)"
