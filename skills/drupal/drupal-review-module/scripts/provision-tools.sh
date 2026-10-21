#!/usr/bin/env bash
set -euo pipefail

MODULE="${1:?Usage: $0 <module>}"
TOOLS_DIR="$PWD/.drupal-review-workspaces/bin"
mkdir -p "$TOOLS_DIR"
printf "*\n" > .drupal-review-workspaces/.gitignore

[ -f "$TOOLS_DIR/drupalorg.phar" ] || curl -fsSL https://github.com/mglaman/drupalorg-cli/releases/latest/download/drupalorg.phar -o "$TOOLS_DIR/drupalorg.phar"
for script in expand_composer_json.php symlink_project.php prepare-phpunit-xml.php; do
  [ -f "$TOOLS_DIR/$script" ] || curl -fsSL "https://git.drupalcode.org/project/gitlab_templates/-/raw/default-ref/scripts/$script" -o "$TOOLS_DIR/$script"
done
sed -i "s|__DIR__ . '/vendor/autoload.php'|getcwd() . '/vendor/autoload.php'|g" "$TOOLS_DIR/symlink_project.php"

php "$TOOLS_DIR/drupalorg.phar" --version
php "$TOOLS_DIR/drupalorg.phar" project:releases "$MODULE" --format=json
