#!/usr/bin/env bash
set -euo pipefail
# shellcheck source=SCRIPTDIR/user-agent.sh
source "$(dirname "${BASH_SOURCE[0]}")/user-agent.sh"

MODULE="${1:?Usage: $0 <module> <version>}"
VERSION="${2:?Usage: $0 <module> <version>}"
ROOT_DIR="$PWD"
TOOLS_DIR="$ROOT_DIR/.drupal-review-workspaces/bin"
WORKSPACE="$ROOT_DIR/.drupal-review-workspaces/$MODULE-$VERSION"
cd "$WORKSPACE"

export IGNORE_PROJECT_DRUPAL_CORE_VERSION=1
DRUPAL_CORE=$(php -r '
  $module = $argv[1];
  $version = $argv[2];
  $rootDir = $argv[3] ?? "";

  $c = json_decode(@file_get_contents("composer.json") ?: "{}", true);
  $raw = $c["require"]["drupal/core"] ?? $c["require"]["drupal/core-recommended"] ?? "";
  if (!$raw && preg_match("/^\s*core_version_requirement\s*:\s*[\"\x27]?([^\"\x27\r\n#]+)/m", @file_get_contents("$module.info.yml") ?: "", $m)) {
    $raw = trim($m[1]);
  }
  if (!$raw && ($x = @simplexml_load_string(@file_get_contents("https://updates.drupal.org/release-history/$module/current", false, stream_context_create(["http" => ["header" => "User-Agent: " . getenv("REVIEW_USER_AGENT") . "\r\n"]]))))) {
    foreach ($x->releases->release ?? [] as $r) {
      if ((string)$r->version === $version && $r->core_compatibility) {
        $raw = (string)$r->core_compatibility;
        break;
      }
    }
    $raw = $raw ?: (string)($x->releases->release[0]->core_compatibility ?? "");
  }

  $hostCore = getenv("HOST_DRUPAL_CORE") ?: "";
  if (!$hostCore && $rootDir && file_exists("$rootDir/composer.json")) {
    $rc = json_decode(@file_get_contents("$rootDir/composer.json") ?: "{}", true);
    $hostCore = $rc["require"]["drupal/core"] ?? $rc["require"]["drupal/core-recommended"] ?? "";
  }
  if (!$hostCore && $rootDir && file_exists("$rootDir/composer.lock")) {
    $lock = json_decode(@file_get_contents("$rootDir/composer.lock") ?: "{}", true);
    foreach (array_merge($lock["packages"] ?? [], $lock["packages-dev"] ?? []) as $pkg) {
      if (in_array($pkg["name"] ?? "", ["drupal/core", "drupal/core-recommended"])) {
        $hostCore = $pkg["version"] ?? "";
        break;
      }
    }
  }
  if (!$hostCore && $rootDir && file_exists("$rootDir/web/core/lib/Drupal.php")) {
    $coreFile = @file_get_contents("$rootDir/web/core/lib/Drupal.php") ?: "";
    if (preg_match("/const\s+VERSION\s*=\s*[\"\x27]([^\"\x27]+)/", $coreFile, $m)) {
      $hostCore = $m[1];
    }
  }

  $hostSemver = "";
  if ($hostCore && preg_match("/(\d+(?:\.\d+)+)/", $hostCore, $vm)) {
    $parts = explode(".", $vm[1]);
    $hostSemver = (count($parts) === 2) ? "{$parts[0]}.{$parts[1]}.0" : $vm[1];
  }

  if ($rootDir && file_exists("$rootDir/vendor/autoload.php")) {
    @include_once "$rootDir/vendor/autoload.php";
  }

  $matchesHost = false;
  if ($hostSemver && $raw) {
    if (class_exists("Composer\\Semver\\Semver")) {
      try {
        $matchesHost = \Composer\Semver\Semver::satisfies($hostSemver, $raw);
      } catch (\Throwable $e) {
        $matchesHost = false;
      }
    }
    if (!$matchesHost) {
      $hParts = explode(".", $hostSemver);
      $hMajor = (int)$hParts[0];
      $hMinor = (int)($hParts[1] ?? 0);
      foreach (preg_split("/\s*\|\|\s*/", trim($raw)) as $part) {
        if (preg_match("/^\^?(\d+)(?:\.(\d+))?/", trim($part), $pm)) {
          $pMajor = (int)$pm[1];
          $pMinor = isset($pm[2]) ? (int)$pm[2] : 0;
          if ($hMajor === $pMajor && $hMinor >= $pMinor) {
            $matchesHost = true;
            break;
          }
        }
      }
    }
  }

  if ($matchesHost && $hostSemver) {
    $parts = explode(".", $hostSemver);
    echo "~{$parts[0]}.{$parts[1]}.0";
  } else {
    $parts = array_filter(preg_split("/\s*\|\|\s*/", trim($raw)));
    usort($parts, fn($a, $b) => version_compare(preg_replace("/^[^0-9]+/", "", $b), preg_replace("/^[^0-9]+/", "", $a)));
    echo implode(" || ", $parts);
  }
' "$MODULE" "$VERSION" "$ROOT_DIR")
export DRUPAL_CORE
PROJECT_FILES="$(
  shopt -s dotglob nullglob
  for entry in *; do
    [ "$entry" = ".git" ] || printf '%s\n' "$entry"
  done
)"
export PROJECT_FILES
if [ -f composer.json ]; then
  cp composer.json composer.json.backup
else
  echo "{}" >composer.json
fi
php "$TOOLS_DIR/expand_composer_json.php" "$MODULE"
composer install --no-interaction --no-progress -q

export _WEB_ROOT="web"
export DRUPAL_PROJECT_FOLDER="web/modules/custom/$MODULE"
php "$TOOLS_DIR/symlink_project.php" --copy
[ -f composer.json.backup ] && mv composer.json.backup "$DRUPAL_PROJECT_FOLDER/composer.json"

cp web/core/phpunit.xml.dist phpunit.xml
php "$TOOLS_DIR/prepare-phpunit-xml.php"
sed -i.bak 's|bootstrap="tests/bootstrap.php"|bootstrap="web/core/tests/bootstrap.php"|g' phpunit.xml && rm -f phpunit.xml.bak
