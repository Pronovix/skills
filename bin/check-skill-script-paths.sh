#!/usr/bin/env bash
# Fails when a skill's Markdown refers to a bundled script that does not exist
# in the skill, or uses an install path (.agents/skills/...) instead of a path
# from the skill folder (scripts/{script}). No third-party skill linter checks
# these paths.
set -euo pipefail

cd "$(dirname "$0")/.."

# The folder of the nearest SKILL.md at or above a file's folder.
skill_dir() {
  local dir
  dir=$(dirname "$1")
  while [[ $dir != . && $dir != / && ! -f $dir/SKILL.md ]]; do
    dir=$(dirname "$dir")
  done
  printf '%s\n' "$dir"
}

rc=0
while IFS= read -r file; do
  while IFS=: read -r number _; do
    echo "error: $file:$number: use a path from the skill folder, not an install path" >&2
    rc=1
  done < <(grep -nE '\.agents/skills/[a-z0-9-]+/' "$file" || true)

  dir=$(skill_dir "$file")
  while IFS= read -r ref; do
    if [[ ! -f $dir/$ref ]]; then
      echo "error: $file: missing bundled script: $ref (in $dir)" >&2
      rc=1
    fi
  done < <(grep -oE '(^|[^A-Za-z0-9._-])scripts/[A-Za-z0-9._-]+' "$file" | sed -E 's#^[^s]*##' | sort -u)
done < <(find skills -name '*.md' -type f | sort)

exit "$rc"
