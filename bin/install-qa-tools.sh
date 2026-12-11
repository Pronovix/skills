#!/usr/bin/env bash
# Installs the QA binaries that Composer and npm do not provide into .tools/bin/.
# CI and local runs use this script, so it is the one source of tool versions.
# Supports Linux x86_64 only (CI runners, DDEV, and the agent container).
set -euo pipefail

cd "$(dirname "$0")/.."

AGNIX_VERSION=v0.66.0
AGNIX_SHA256=991d0e9437ad7071e9654ed2fda03b02a677dac9f7ea910080565cfff8787319
SHELLCHECK_VERSION=v0.12.0
SHELLCHECK_SHA256=11b3672390576d2dc9d7172d52d51a90f917100b07e0f840a1a96bcc6bc9294e
SHFMT_VERSION=v3.15.0
SHFMT_SHA256=f2492d84c0608cccadabf7b1f94f0b669352f17c5d19ecac5f1418b6835f5e41

if [[ "$(uname -s)/$(uname -m)" != Linux/x86_64 ]]; then
  echo "error: supports Linux x86_64 only, not $(uname -s)/$(uname -m)" >&2
  exit 1
fi

BIN_DIR="$PWD/.tools/bin"
mkdir -p "$BIN_DIR"
TMP_DIR=$(mktemp -d)
trap 'rm -rf "$TMP_DIR"' EXIT

# download <url> <sha256> <file>: downloads <url> to <file> and verifies it.
download() {
  curl -fsSLo "$3" "$1"
  echo "$2  $3" | sha256sum -c --quiet -
}

# is_current <name> <version>: true when the installed binary has <version>.
is_current() {
  [[ -x "$BIN_DIR/$1" && "$(cat "$BIN_DIR/.$1.version" 2>/dev/null)" == "$2" ]]
}

mark_current() {
  echo "$2" >"$BIN_DIR/.$1.version"
  echo "Installed $1 $2"
}

if ! is_current agnix "$AGNIX_VERSION"; then
  download "https://github.com/agent-sh/agnix/releases/download/$AGNIX_VERSION/agnix-x86_64-unknown-linux-gnu.tar.gz" \
    "$AGNIX_SHA256" "$TMP_DIR/agnix.tar.gz"
  tar -xzf "$TMP_DIR/agnix.tar.gz" -C "$TMP_DIR" agnix
  install -m 0755 "$TMP_DIR/agnix" "$BIN_DIR/agnix"
  mark_current agnix "$AGNIX_VERSION"
fi

if ! is_current shellcheck "$SHELLCHECK_VERSION"; then
  download "https://github.com/koalaman/shellcheck/releases/download/$SHELLCHECK_VERSION/shellcheck-$SHELLCHECK_VERSION.linux.x86_64.tar.gz" \
    "$SHELLCHECK_SHA256" "$TMP_DIR/shellcheck.tar.gz"
  tar -xzf "$TMP_DIR/shellcheck.tar.gz" -C "$TMP_DIR" "shellcheck-$SHELLCHECK_VERSION/shellcheck"
  install -m 0755 "$TMP_DIR/shellcheck-$SHELLCHECK_VERSION/shellcheck" "$BIN_DIR/shellcheck"
  mark_current shellcheck "$SHELLCHECK_VERSION"
fi

if ! is_current shfmt "$SHFMT_VERSION"; then
  download "https://github.com/mvdan/sh/releases/download/$SHFMT_VERSION/shfmt_${SHFMT_VERSION}_linux_amd64" \
    "$SHFMT_SHA256" "$TMP_DIR/shfmt"
  install -m 0755 "$TMP_DIR/shfmt" "$BIN_DIR/shfmt"
  mark_current shfmt "$SHFMT_VERSION"
fi
