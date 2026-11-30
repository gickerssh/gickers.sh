#!/usr/bin/env bash
# ==============================================================================
#  gickers.sh — One-Shot Production Installer & Deployment Wizard
#  Inspired by Charmbracelet Gum (TokyoNight High Contrast Theme)
# ==============================================================================
set -euo pipefail

# Global Git security configuration (disable dubious ownership checks across all users/processes)
export GIT_CONFIG_COUNT=1
export GIT_CONFIG_KEY_0="safe.directory"
export GIT_CONFIG_VALUE_0="*"
git config --global --add safe.directory "*" 2>/dev/null || true
if [ "$(id -u 2>/dev/null || echo 1)" -eq 0 ]; then
    git config --system --add safe.directory "*" 2>/dev/null || true
fi

__GUM_LIB__

