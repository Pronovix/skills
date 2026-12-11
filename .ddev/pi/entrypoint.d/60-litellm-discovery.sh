#!/usr/bin/env bash
#ddev-generated
set -eu -o pipefail

# Pi's global PI_OFFLINE switch (set by ddev-pi) suppresses all automatic
# network activity, including the LiteLLM provider's startup model catalog
# discovery. As of pi-provider-litellm 2.x+ (this addon requires >=4.9.0),
# ANY set value of PI_OFFLINE -- including "0" or an empty string -- disables
# that activation-time discovery (isHostOffline() only checks whether the
# variable is defined). See:
#   https://github.com/balcsida/pi-provider-litellm/issues/136
#   https://github.com/balcsida/pi-provider-litellm/issues/155
#
# `pi update --models` does NOT help here: it only refreshes Pi's built-in
# model catalog (@earendil-works/pi-ai/providers/all) and never loads
# extensions, so it can never reach pi-provider-litellm's registered
# "litellm" provider.
#
# The only confirmed-working escape hatch is the `/litellm-refresh` slash
# command that pi-provider-litellm itself registers, which calls
# `ctx.modelRegistry.refresh({ allowNetwork: true, force: true })` directly,
# bypassing PI_OFFLINE for this one trusted, pre-configured proxy. We drive
# it here non-interactively in print mode (`pi -p --no-session`) with closed
# stdin so the model catalog is already populated and cached
# (~/.pi/agent/models-store.json) before any user or script runs pi for the first time.
#
# This hook is skipped whenever LITELLM_BASE_URL or LITELLM_API_KEY are
# missing (no connection details configured yet), or when the user
# explicitly opted out of LiteLLM discovery via LITELLM_OFFLINE=1 or
# LITELLM_DISCOVERY_TIMEOUT_MS=0 (pi-provider-litellm still honours both
# under /litellm-refresh).

if [ -z "${LITELLM_BASE_URL:-}" ] || [ -z "${LITELLM_API_KEY:-}" ]; then
  echo "LiteLLM model discovery skipped: LITELLM_BASE_URL and/or LITELLM_API_KEY are not set."
  exit 0
fi

if [ "${LITELLM_OFFLINE:-0}" = "1" ]; then
  echo "LiteLLM model discovery skipped: LITELLM_OFFLINE=1."
  exit 0
fi

if [ "${LITELLM_DISCOVERY_TIMEOUT_MS:-}" = "0" ]; then
  echo "LiteLLM model discovery skipped: LITELLM_DISCOVERY_TIMEOUT_MS=0."
  exit 0
fi

echo "Running initial LiteLLM model discovery against ${LITELLM_BASE_URL}..."

DISCOVERY_OUTPUT="$(timeout 30 pi -p --no-session "/litellm-refresh" < /dev/null 2>&1 || true)"

if printf '%s' "${DISCOVERY_OUTPUT}" | grep -q -E 'refreshed [0-9]+ models?'; then
  echo "LiteLLM model discovery completed."
else
  echo "WARNING: LiteLLM model discovery did not confirm success; cached models (if any) will be used until the next successful refresh (run /litellm-refresh inside pi, or rerun this hook via a container restart)." >&2
  echo "${DISCOVERY_OUTPUT}" >&2
fi
