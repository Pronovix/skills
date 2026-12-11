#!/usr/bin/env bash
#ddev-generated

if [ -z "${LITELLM_API_KEY:-}" ]; then
  echo "================================================================="
  echo " WARNING: LITELLM_API_KEY is not set!"
  echo " Please set your personal LiteLLM API key globally in:"
  echo "   <global-ddev-dir>/.env.pi (e.g. ~/.ddev/.env.pi or ~/.config/ddev/.env.pi)"
  echo " or per-project in:"
  echo "   .ddev/.env.pi.local"
  echo " and then run:"
  echo "   ddev restart && ddev start --profiles=pi"
  echo "================================================================="
fi
