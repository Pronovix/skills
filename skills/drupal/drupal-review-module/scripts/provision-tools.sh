#!/usr/bin/env bash
set -euo pipefail

MODULE="${1:?Usage: $0 <module>}"
TOOLS_DIR="$PWD/.drupal-review-workspaces/bin"
# shellcheck source=SCRIPTDIR/user-agent.sh
source "$(dirname "${BASH_SOURCE[0]}")/user-agent.sh"
mkdir -p "$TOOLS_DIR"
printf "*\n" >.drupal-review-workspaces/.gitignore

if [ -f "$TOOLS_DIR/drupalorg.phar" ]; then
  php "$TOOLS_DIR/drupalorg.phar" self:update -n -q 2>/dev/null || true
else
  curl -fsSL -A "$REVIEW_USER_AGENT" https://github.com/mglaman/drupalorg-cli/releases/latest/download/drupalorg.phar -o "$TOOLS_DIR/drupalorg.phar"
fi
for script in expand_composer_json.php symlink_project.php prepare-phpunit-xml.php; do
  [ -f "$TOOLS_DIR/$script" ] || curl -fsSL -A "$REVIEW_USER_AGENT" "https://git.drupalcode.org/project/gitlab_templates/-/raw/default-ref/scripts/$script" -o "$TOOLS_DIR/$script"
done
sed -i.bak "s|__DIR__ . '/vendor/autoload.php'|getcwd() . '/vendor/autoload.php'|g" "$TOOLS_DIR/symlink_project.php" && rm -f "$TOOLS_DIR/symlink_project.php.bak"

php "$TOOLS_DIR/drupalorg.phar" --version
php "$TOOLS_DIR/drupalorg.phar" project:releases "$MODULE" --format=json
