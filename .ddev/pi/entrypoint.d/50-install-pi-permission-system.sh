#!/usr/bin/env bash
#ddev-generated
set -eu -o pipefail

# Determine version of pi-permission-system to install
WANTED_VERSION="${PI_PERMISSION_SYSTEM_VERSION:-^42.2.0}"
INSTALL_SPEC="npm:@gotgenes/pi-permission-system@${WANTED_VERSION}"

# TODO: Remove legacy pi-guard cleanup when 1.0.0 is released
if [ -f "/home/pi/.entrypoint.d/50-install-pi-guard.sh" ]; then
  echo "WARNING: Obsolete hook /home/pi/.entrypoint.d/50-install-pi-guard.sh detected!"
  echo "Please remove .ddev/pi/entrypoint.d/50-install-pi-guard.sh from your host project."
fi

if pi list 2>/dev/null | grep -q "pi-guard"; then
  echo "Removing obsolete pi-guard package..."
  pi remove npm:pi-guard || true
fi

echo "Checking pi-permission-system installation..."

# Define settings.json path
SETTINGS_FILE="${HOME}/.pi/agent/settings.json"

# Check if the package is already installed and matches the resolved WANTED_VERSION
if ! pi list 2>/dev/null | grep -q "@gotgenes/pi-permission-system" || [ ! -f "${SETTINGS_FILE}" ] || ! grep -q "${INSTALL_SPEC}" "${SETTINGS_FILE}" 2>/dev/null; then
  echo "Installing ${INSTALL_SPEC} globally via pi install..."
  pi install "${INSTALL_SPEC}"
else
  echo "pi-permission-system (${INSTALL_SPEC}) is already installed."
fi

# Ensure settings.json exists and clean up legacy pi-guard config if present
if [ -f "${SETTINGS_FILE}" ]; then
  TMP_FILE=$(mktemp)
  # TODO: Remove legacy .guard cleanup when 1.0.0 is released
  jq 'del(.guard)' "${SETTINGS_FILE}" > "${TMP_FILE}"
  mv "${TMP_FILE}" "${SETTINGS_FILE}"
fi

# Inject / merge default configuration for pi-permission-system
echo "Configuring pi-permission-system with default, user level rules..."
CONFIG_DIR="${HOME}/.pi/agent/extensions/pi-permission-system"
CONFIG_FILE="${CONFIG_DIR}/config.json"
mkdir -p "${CONFIG_DIR}"

# Restrict permissions on permission-forwarding directory to mitigate multi-agent traversal
mkdir -p "${HOME}/.pi/agent/sessions/permission-forwarding"
chmod 700 "${HOME}/.pi/agent/sessions/permission-forwarding"

# Note: Explicit deny rules under "bash" (sudo, bash -c, sh -c, eval) are critical:
# In @gotgenes/pi-permission-system, YOLO mode (yoloMode: true) auto-approves residual
# wrapper floors and unparseable commands (upstream design #712). Explicit "action": "deny"
# rules survive and override YOLO mode, ensuring opaque shell wrappers and dynamic
# string execution cannot bypass AST inspection even under YOLO mode.
cat <<'EOF' > "${CONFIG_FILE}"
{
  "$schema": "https://raw.githubusercontent.com/gotgenes/pi-packages/main/packages/pi-permission-system/schemas/permissions.schema.json",
  "permission": {
    "*": "ask",
    "external_directory": "ask",
    "path": {
      "*": "allow",
      "**/.git": "deny",
      "**/.git/**": "deny",
      "auth.json": "deny",
      "**/auth.json": "deny",
      "*.pem": "deny",
      "*.key": "deny",
      "**/.ssh/**": "deny",
      "*.env*": "deny",
      "**/.env.example": "allow",
      "**/.env.sample": "allow",
      "**/.env.dist": "allow",
      "**/.env.template": "allow",
      "**/.ddev": "ask",
      "**/.ddev/**": "ask"
    },
    "read": {
      "*": "allow",
      "**/.git": "deny"
    },
    "write": {
      "*": "ask",
      "/dev/null": "allow"
    },
    "edit": {
      "*": "ask"
    },
    "bash": {
      "*": "ask",
      "sudo *": {
        "action": "deny",
        "reason": "Sudo is forbidden inside container; privilege escalation is blocked."
      },
      "bash -c *": {
        "action": "deny",
        "reason": "Nested shell string execution is forbidden because string arguments bypass AST inspection and command enumeration."
      },
      "sh -c *": {
        "action": "deny",
        "reason": "Nested shell string execution is forbidden because string arguments bypass AST inspection and command enumeration."
      },
      "eval *": {
        "action": "deny",
        "reason": "Dynamic eval execution is forbidden because uninspected runtime strings bypass static AST analysis."
      },
      "git status *": "allow",
      "ls *": "allow",
      "pwd *": "allow"
    },
    "find": "allow",
    "grep": "allow",
    "ls": "allow"
  }
}
EOF

echo "pi-permission-system configuration successfully applied."
