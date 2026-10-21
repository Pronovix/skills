#!/usr/bin/env bash
set -euo pipefail

MODULE="${1:?Usage: $0 <module> <version>}"
VERSION="${2:?Usage: $0 <module> <version>}"
WORKSPACE="$PWD/.drupal-review-workspaces/$MODULE-$VERSION"
cd "$WORKSPACE"

composer require --dev mxr576/ddqg-composer-audit -W --no-interaction --no-progress -q
composer audit --format=table || true
vendor/bin/phpcs --standard=Drupal,DrupalPractice --report=emacs "web/modules/custom/$MODULE" || true
vendor/bin/phpstan analyze -l 5 --no-progress --error-format=raw "web/modules/custom/$MODULE" || true

head -n 100 "web/modules/custom/$MODULE/composer.json" "web/modules/custom/$MODULE/package.json" $(find "web/modules/custom/$MODULE" -name '*.info.yml') 2>/dev/null || true
echo "Files: $(find "web/modules/custom/$MODULE" -type f | wc -l) | LOC: $(find "web/modules/custom/$MODULE" -type f \( -name '*.php' -o -name '*.module' -o -name '*.inc' -o -name '*.install' -o -name '*.theme' -o -name '*.js' \) -exec cat {} + | wc -l)"
