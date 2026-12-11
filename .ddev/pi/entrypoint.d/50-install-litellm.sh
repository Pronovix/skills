#!/usr/bin/env bash
#ddev-generated
set -eu -o pipefail

WANTED_VERSION="${PI_PROVIDER_LITELLM_VERSION:-^4.9.0}"

INSTALL_SPEC="npm:pi-provider-litellm@${WANTED_VERSION}"

echo "Checking pi-provider-litellm installation..."

# Define settings.json path
SETTINGS_FILE="${HOME}/.pi/agent/settings.json"

# Check if the package is already installed and matches the resolved WANTED_VERSION
if ! pi list 2>/dev/null | grep -q "pi-provider-litellm" || [ ! -f "${SETTINGS_FILE}" ] || ! grep -q "${INSTALL_SPEC}" "${SETTINGS_FILE}" 2>/dev/null; then
  echo "Installing ${INSTALL_SPEC} globally via pi install..."
  
  pi install "${INSTALL_SPEC}"
else
  echo "pi-provider-litellm (${INSTALL_SPEC}) is already installed."
fi
