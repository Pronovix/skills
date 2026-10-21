#!/usr/bin/env bash
set -euo pipefail

MODULE="${1:?Usage: $0 <module> <version>}"
VERSION="${2:?Usage: $0 <module> <version>}"
TOOLS_DIR="$PWD/.drupal-review-workspaces/bin"
WORKSPACE="$PWD/.drupal-review-workspaces/$MODULE-$VERSION"
cd "$WORKSPACE"

export IGNORE_PROJECT_DRUPAL_CORE_VERSION=1
export DRUPAL_CORE=$(php -r '
  $c = json_decode(@file_get_contents("composer.json") ?: "{}", true);
  $raw = $c["require"]["drupal/core"] ?? $c["require"]["drupal/core-recommended"] ?? "";
  if (!$raw && preg_match("/^\s*core_version_requirement\s*:\s*[\"'\'']?([^\"'\''\r\n#]+)/m", @file_get_contents("$argv[1].info.yml") ?: "", $m)) $raw = $m[1];
  if (!$raw && ($x = @simplexml_load_string(@file_get_contents("https://updates.drupal.org/release-history/$argv[1]/current")))) {
    foreach ($x->releases->release ?? [] as $r) if ((string)$r->version === $argv[2] && $r->core_compatibility) { $raw = (string)$r->core_compatibility; break; }
    $raw = $raw ?: (string)($x->releases->release[0]->core_compatibility ?? "");
  }
  $parts = array_filter(preg_split("/\s*\|\|\s*/", trim($raw)));
  usort($parts, fn($a, $b) => version_compare(preg_replace("/^[^0-9]+/", "", $b), preg_replace("/^[^0-9]+/", "", $a)));
  echo implode(" || ", $parts);
' "$MODULE" "$VERSION")
export PROJECT_FILES="$(ls -A --ignore=.git)"
if [ -f composer.json ]; then
  cp composer.json composer.json.backup
else
  echo "{}" > composer.json
fi
php "$TOOLS_DIR/expand_composer_json.php" "$MODULE"
composer install --no-interaction --no-progress -q

export _WEB_ROOT="web"
export DRUPAL_PROJECT_FOLDER="web/modules/custom/$MODULE"
php "$TOOLS_DIR/symlink_project.php" --copy
[ -f composer.json.backup ] && mv composer.json.backup "$DRUPAL_PROJECT_FOLDER/composer.json"

cp web/core/phpunit.xml.dist phpunit.xml
php "$TOOLS_DIR/prepare-phpunit-xml.php"
sed -i 's|bootstrap="tests/bootstrap.php"|bootstrap="web/core/tests/bootstrap.php"|g' phpunit.xml
